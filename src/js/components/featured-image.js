/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

import { ToggleControl } from '@wordpress/components';
import { withDispatch, withSelect } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';

// The lock of the flag, e.g. on a translation that gets it from its original.
const getLock = () => window.CLD_TRANSFORMATIONS_LOCK?.featuredOverwrite;

const LockHelp = ( { lock } ) => (
	<>
		{ lock.text }
		{ lock.url && (
			<>
				{ ' ' }
				<a href={ lock.url }>{ lock.link }</a>
			</>
		) }
	</>
);

// The featured image panel of the post sidebar. Since WordPress 7.2 it uses the featured_media
// field, which flags the featured image flow but doesn't pass a modal class.
const isFeaturedImage = ( props ) =>
	!! (
		props.modalClass ||
		props.featuredImageFlow ||
		props.unstableFeaturedImageFlow
	);

// Set our component.
let FeaturedTransformationsToggle = ( props ) => {
	const lock = getLock();

	return (
		<>
			{ isFeaturedImage( props ) && (
				<ToggleControl
					label={ __(
						'Overwrite Cloudinary Global Transformations',
						'cloudinary'
					) }
					checked={ props.overwrite_featured_transformations }
					onChange={ ( value ) => props.setOverwrite( value ) }
					className="cloudinary-overwrite-transformations"
					disabled={ !! lock }
					help={ lock ? <LockHelp lock={ lock } /> : undefined }
					__nextHasNoMarginBottom={ true }
				/>
			) }
		</>
	);
};

// Setup our properties.
FeaturedTransformationsToggle = withSelect( ( select ) => ( {
	overwrite_featured_transformations:
		select( 'core/editor' )?.getEditedPostAttribute( 'meta' )
			._cloudinary_featured_overwrite ?? false,
} ) )( FeaturedTransformationsToggle );

// Setup our update method.
FeaturedTransformationsToggle = withDispatch( ( dispatch ) => {
	return {
		setOverwrite: ( value ) => {
			if ( getLock() ) {
				return;
			}
			dispatch( 'core/editor' ).editPost( {
				meta: { _cloudinary_featured_overwrite: value },
			} );
		},
	};
} )( FeaturedTransformationsToggle );

// This filter callback must return a class component because the original from core is a class component. See:
// https://github.com/WordPress/gutenberg/blob/95188199c8b8045322d7f75a2666d47ea6504ad2/packages/media-utils/src/components/media-upload/index.js#L227
// If this callback returns a function component and other components use the same filter expecting a class component, the
// resulting error will break the editor.
// @see https://github.com/ampproject/amp-wp/issues/5534
const cldFilterFeatured = ( InitialMediaUpload ) => {
	return class CloudinaryMediaUpload extends InitialMediaUpload {
		render() {
			// We only need this on a MediaUpload component that has a value.
			return (
				<>
					{ super.render() }
					{ !! this.props.value && (
						<FeaturedTransformationsToggle { ...this.props } />
					) }
				</>
			);
		}
	};
};

// Setup an init wrapper.
const Featured = {
	_init() {
		// Add it to Media Upload to allow for deeper connection with getting
		// the media object, to determine if an asset has transformations.
		// Also adds deeper support for other image types within Guttenberg.
		// @todo: find other locations (i.e Video poster).
		addFilter(
			'editor.MediaUpload',
			'cloudinary/filter-featured-image',
			cldFilterFeatured
		);
	},
};

// Push Init.
Featured._init();

// Export to keep it in scope.
export default Featured;
