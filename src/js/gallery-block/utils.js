import Dot from 'dot-object';
import cloneDeep from 'lodash/cloneDeep';
import { dispatch } from '@wordpress/data';

export const showNotice = ( { status, message, options = {} } ) => {
	dispatch( 'core/notices' ).createNotice(
		status, // Can be one of: success, info, warning, error.
		message,
		{ isDismissible: true, ...options }
	);
};

const dec2hex = ( dec ) => {
	return dec < 10 ? '0' + String( dec ) : dec.toString( 16 );
};

export const generateId = ( len ) => {
	const arr = new Uint8Array( ( len || 40 ) / 2 );
	window.crypto.getRandomValues( arr );
	return Array.from( arr, dec2hex ).join( '' );
};

export const sortObject = ( object ) => {
	const sortedObj = {};
	const keys = Object.keys( object );

	keys.sort();

	for ( const index in keys ) {
		const key = keys[ index ];
		if (
			typeof object[ key ] === 'object' &&
			! ( object[ key ] instanceof Array )
		) {
			sortedObj[ key ] = sortObject( object[ key ] );
		} else {
			sortedObj[ key ] = object[ key ];
		}
	}

	return sortedObj;
};

export const toBlockAttributes = ( object ) => {
	const blockAttributes = {};

	Object.keys( object ).forEach( ( key ) => {
		blockAttributes[ key ] = {
			type: typeof object[ key ],
			default: object[ key ],
		};
	} );

	return blockAttributes;
};

export const convertColors = ( color ) => {
	const reg = /var\((.*)\)/g;
	const res = reg.exec( color );
	const convertedColor = res
		? getComputedStyle( document.documentElement ).getPropertyValue(
				res[ 1 ]
			)
		: color;
	return convertedColor;
};

/**
 * Whether a gallery asset is a video.
 *
 * @param {Object} asset The gallery asset.
 * @return {boolean} True for a video.
 */
export const isVideo = ( asset ) => 'video' === asset?.mediaType;

const isSameAttachment = ( a, b ) =>
	Number( a.attachmentId ) === Number( b.attachmentId );

/**
 * Keep the gallery's videos when its images change.
 *
 * The image picker neither shows nor returns videos, so a selection made there
 * says nothing about them. Each video stays right after the asset it followed.
 *
 * @param {Object[]} previous The gallery assets before the change.
 * @param {Object[]} next     The newly selected assets.
 * @return {Object[]} The new selection, with the videos it was missing.
 */
export const keepVideos = ( previous, next ) => {
	const merged = [ ...next ];

	previous.forEach( ( asset, index ) => {
		if (
			! isVideo( asset ) ||
			next.some( ( item ) => isSameAttachment( item, asset ) )
		) {
			return;
		}

		// The closest asset before the video that is still in the gallery.
		let position = 0;
		for ( let i = index - 1; i >= 0 && ! position; i-- ) {
			position =
				merged.findIndex( ( item ) =>
					isSameAttachment( item, previous[ i ] )
				) + 1;
		}

		merged.splice( position, 0, asset );
	} );

	return merged;
};

/**
 * Add assets to the end of the gallery, except the ones that are already in it.
 *
 * @param {Object[]} current The gallery assets.
 * @param {Object[]} assets  The assets to add.
 * @return {Object[]} The new gallery assets, or the current array if there is nothing to add.
 */
export const addAssets = ( current, assets ) => {
	const added = assets.filter(
		( asset ) =>
			! current.some( ( item ) => isSameAttachment( item, asset ) )
	);

	return added.length ? [ ...current, ...added ] : current;
};

export const setupAttributesForRendering = ( attributes ) => {
	const dot = new Dot( '_' );

	const attributesClone = cloneDeep( attributes );
	const { selectedImages: mediaAssets, ...config } = dot.object(
		attributesClone,
		{}
	);

	config.mediaAssets = mediaAssets;

	if ( config?.displayProps?.mode !== 'classic' ) {
		delete config.transition;
	} else {
		delete config.displayProps.columns;
	}

	if ( 'pad' !== config?.transformation_crop ) {
		delete config.transformation_background;
	}

	if ( 'pad' !== config?.transformation?.crop ) {
		delete config.transformation.background;
	}

	if ( config?.themeProps?.primary ) {
		config.themeProps.primary = convertColors(
			config?.themeProps?.primary
		);
	}

	if ( config?.themeProps?.onPrimary ) {
		config.themeProps.onPrimary = convertColors(
			config?.themeProps?.onPrimary
		);
	}

	if ( config?.themeProps?.active ) {
		config.themeProps.active = convertColors( config?.themeProps?.active );
	}

	return config;
};

/**
 * Parse the block's Custom Settings into an object.
 *
 * The `customSettings` attribute is stored as JSON text. It is decoded the
 * same way the front end does before being merged over the gallery config.
 * Invalid JSON, or JSON that is not an object, is ignored.
 *
 * @param {string|Object} customSettings The Custom Settings attribute value.
 * @return {Object} The parsed settings, or an empty object.
 */
export const parseCustomSettings = ( customSettings ) => {
	let parsed = customSettings;

	if ( 'string' === typeof customSettings ) {
		try {
			parsed = JSON.parse( customSettings );
		} catch {
			return {};
		}
	}

	if ( ! parsed || 'object' !== typeof parsed || Array.isArray( parsed ) ) {
		return {};
	}

	return parsed;
};
