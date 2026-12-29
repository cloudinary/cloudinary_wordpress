<?php
/**
 * Manages Gallery Widget and Block settings.
 *
 * @package Cloudinary
 */

namespace Cloudinary\Media;

use Cloudinary\Plugin;
use Cloudinary\Settings\Setting;
use Cloudinary\Media;
use Cloudinary\REST_API;
use Cloudinary\Settings_Component;
use Cloudinary\Utils;
use WP_Screen;

/**
 * Class Gallery.
 *
 * Handles gallery.
 */
class Gallery extends Settings_Component {

	/**
	 * The enqueue script handle for the gallery widget lib.
	 *
	 * @var string
	 */
	const GALLERY_LIBRARY_HANDLE = 'cld-gallery';

	/**
	 * This is a "false" mime type for GLB files.
	 *
	 * Canonically, the correct mime type for GLB files is `model/gltf-binary`,
	 * however we need to fake an `image/` mime type to make the gallery
	 * picker to list GLB files.
	 */
	const GALLERY_GLB_MIME_TYPE = 'image/glb';

	/**
	 * Holds the settings slug.
	 *
	 * @var string
	 */
	public $settings_slug = 'gallery';

	/**
	 * Holds the sync settings object.
	 *
	 * @var \Cloudinary\Settings|Setting
	 */
	public $settings;

	/**
	 * The default config in case no settings are saved.
	 *
	 * @var array
	 */
	public static $default_config = array(
		'mediaAssets'      => array(),
		'transition'       => 'fade',
		'aspectRatio'      => '3:4',
		'navigation'       => 'always',
		'zoom'             => true,
		'carouselLocation' => 'top',
		'carouselOffset'   => 5,
		'carouselStyle'    => 'thumbnails',
		'displayProps'     => array(
			'mode'    => 'classic',
			'columns' => 1,
		),
		'indicatorProps'   => array( 'shape' => 'round' ),
		'themeProps'       => array(
			'primary'   => '#cf2e2e',
			'onPrimary' => '#000000',
			'active'    => '#777777',
		),
		'zoomProps'        => array(
			'type'           => 'popup',
			'viewerPosition' => 'bottom',
			'trigger'        => 'click',
		),
		'thumbnailProps'   => array(
			'width'                  => 64,
			'height'                 => 64,
			'navigationShape'        => 'radius',
			'selectedStyle'          => 'gradient',
			'selectedBorderPosition' => 'all',
			'selectedBorderWidth'    => 4,
			'mediaSymbolShape'       => 'round',
		),
		'customSettings'   => '',
	);

	/**
	 * Holds instance of the Media class.
	 *
	 * @var Media
	 */
	public $media;

	/**
	 * Holds the current config.
	 *
	 * @var array
	 */
	protected $config = array();

	/**
	 * Init gallery.
	 *
	 * @param Plugin $plugin Main class instance.
	 */
	public function __construct( Plugin $plugin ) {
		parent::__construct( $plugin );
		$this->media = $plugin->get_component( 'media' );
		$this->setup_hooks();
	}

	/**
	 * Gets the gallery settings in the expected json format.
	 *
	 * @return array
	 */
	public function get_config() {
		$screen = null;

		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
		}

		$config = ! empty( $this->settings->get_value( 'gallery_config' ) ) ?
			$this->settings->get_value( 'gallery_config' ) :
			self::$default_config;

		$this->config = $this->maybe_decode_config( $config );
		$config       = Utils::array_filter_recursive( $this->config ); // Remove empty values.

		$config['cloudName'] = $this->plugin->components['connect']->get_cloud_name();

		/**
		 * Filter the gallery HTML container.
		 *
		 * @param string $selector The target HTML selector.
		 */
		$config['container'] = apply_filters( 'cloudinary_gallery_html_container', '' );

		$credentials = $this->plugin->components['connect']->get_credentials();

		// Do not use privateCdn and secureDistribution on gallery settings page.
		if (
			! empty( $credentials['cname'] )
			&& ( ! $screen instanceof WP_Screen || 'cloudinary_page_cloudinary_gallery' !== $screen->id )
		) {
			$config['secureDistribution'] = $credentials['cname'];
			$config['privateCdn']         = true;
		}

		/**
		 * Filter the gallery configuration.
		 *
		 * @param array $config The current gallery config.
		 */
		$config = apply_filters( 'cloudinary_gallery_config', $config );

		$config['queryParam'] = 'AA';

		// Make sure custom settings are a json string.
		if ( ! empty( $config['customSettings'] ) && is_array( $config['customSettings'] ) ) {
			$config['customSettings'] = wp_json_encode( $config['customSettings'] );
		}

		return $config;
	}

	/**
	 * Register frontend assets for the gallery.
	 */
	public function enqueue_gallery_library() {
		// Bail enqueuing the scripts if conditions aren't met.
		if ( ! $this->maybe_enqueue_scripts() ) {
			return;
		}

		$this->enqueue_library_script();

		// Add the config once, even if the library was already enqueued
		// without it (e.g. for the editor canvas on `enqueue_block_assets`).
		if ( ! $this->has_inline_config() ) {
			$json_config = wp_json_encode( $this->get_config() );
			wp_add_inline_script( self::GALLERY_LIBRARY_HANDLE, "var CLD_GALLERY_CONFIG = {$json_config};" );
		}

		wp_enqueue_script(
			'cloudinary-gallery-init',
			$this->plugin->dir_url . 'js/gallery-init.js',
			array( self::GALLERY_LIBRARY_HANDLE ),
			$this->plugin->version,
			true
		);
	}

	/**
	 * Enqueue the Product Gallery library script.
	 */
	private function enqueue_library_script() {
		wp_enqueue_script(
			self::GALLERY_LIBRARY_HANDLE,
			CLOUDINARY_ENDPOINTS_GALLERY,
			array(),
			$this->plugin->version,
			true
		);
	}

	/**
	 * Check whether the gallery config has been added to the library script.
	 *
	 * @return bool
	 */
	private function has_inline_config() {
		$inline = wp_scripts()->get_data( self::GALLERY_LIBRARY_HANDLE, 'after' );

		return is_array( $inline ) && false !== strpos( implode( '', $inline ), 'var CLD_GALLERY_CONFIG' );
	}

	/**
	 * Get the delivery settings of the connected account for rendering galleries.
	 *
	 * Used both on the front end and for the block editor preview, so that
	 * both render with the same cloud name and custom domain settings.
	 *
	 * @return array
	 */
	protected function get_delivery_config() {
		$config = array(
			'cloudName' => $this->plugin->components['connect']->get_cloud_name(),
		);

		$credentials = $this->plugin->components['connect']->get_credentials();

		if ( ! empty( $credentials['cname'] ) ) {
			$config['secureDistribution'] = $credentials['cname'];
			$config['privateCdn']         = true;
		}

		return $config;
	}

	/**
	 * Enqueue admin UI scripts if needed.
	 */
	public function enqueue_admin_scripts() {
		if ( Utils::get_active_setting() !== $this->settings->get_setting( $this->settings_slug ) ) {
			return;
		}

		$this->block_editor_scripts_styles();

		wp_enqueue_style(
			'cloudinary-gallery-settings-css',
			$this->plugin->dir_url . 'css/gallery-ui.css',
			array(),
			$this->plugin->version
		);

		// Styles for the shared gallery controls (e.g. the Layout radio group)
		// used by the settings page preview app. These live in `gallery.scss`,
		// which is bundled with the `gallery` (settings) entry but is not
		// auto-enqueued, so load it explicitly here.
		wp_enqueue_style(
			'cloudinary-gallery-controls-css',
			$this->plugin->dir_url . 'css/gallery.css',
			array(),
			$this->plugin->version
		);

		$script = array(
			'slug'      => 'gallery_config',
			'src'       => $this->plugin->dir_url . 'js/gallery.js',
			'in_footer' => true,
		);

		$asset = $this->get_asset();
		wp_enqueue_script( $script['slug'], $script['src'], $asset['dependencies'], $asset['version'], $script['in_footer'] );

		$color_palette = array_filter( (array) get_theme_support( 'editor-color-palette' ) );
		if ( ! empty( $color_palette ) ) {
			$color_palette = array_shift( $color_palette );
		}
		$color_palette = wp_json_encode( $color_palette );
		wp_add_inline_script( $script['slug'], "var CLD_THEME_COLORS = $color_palette;", 'before' );
	}

	/**
	 * Retrieve asset dependencies.
	 *
	 * @param string $script The script slug to get the generated asset file for.
	 *
	 * @return array
	 */
	private function get_asset( $script = 'gallery' ) {
		$asset = require $this->plugin->dir_path . 'js/' . $script . '.asset.php'; // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable

		$asset['dependencies'] = array_filter(
			$asset['dependencies'],
			static function ( $dependency ) {
				return false === strpos( $dependency, '/' );
			}
		);

		return $asset;
	}

	/**
	 * Register blocked editor assets for the gallery.
	 */
	public function block_editor_scripts_styles() {
		$this->enqueue_gallery_library();

		$asset = $this->get_asset( 'gallery-block' );

		wp_enqueue_script(
			'cloudinary-gallery-block-js',
			$this->plugin->dir_url . 'js/gallery-block.js',
			array_merge( $asset['dependencies'], array( self::GALLERY_LIBRARY_HANDLE ) ),
			$asset['version'],
			true
		);

		wp_add_inline_script( 'cloudinary-gallery-block-js', 'var CLD_REST_ENDPOINT = "/' . REST_API::BASE . '";', 'before' );

		$delivery_config = wp_json_encode( $this->get_delivery_config() );
		wp_add_inline_script( 'cloudinary-gallery-block-js', "var CLD_GALLERY_DELIVERY = {$delivery_config};", 'before' );
	}

	/**
	 * Enqueue the gallery block editor styles and the gallery library for the editor canvas.
	 *
	 * Registered on `enqueue_block_assets` so the styles are injected into the
	 * iframed block editor correctly. As of WordPress 7.1 the post editor is
	 * always iframed, and styles added via `enqueue_block_editor_assets` are
	 * flagged as being added to the iframe incorrectly.
	 */
	public function block_editor_styles() {
		if ( ! is_admin() ) {
			return;
		}

		// The gallery block preview is rendered inside the editor canvas, which
		// is an iframe in the iframed block editor. The Product Gallery library
		// must be loaded in that document too, since the widget looks up its
		// container in its own document and validates its config against its
		// own frame's globals.
		if ( $this->maybe_enqueue_scripts() ) {
			$this->enqueue_library_script();
		}

		wp_enqueue_style(
			'cloudinary-gallery-block-css',
			$this->plugin->dir_url . 'css/gallery-block.css',
			array(),
			$this->plugin->version
		);
	}

	/**
	 * Fetches image public id and transformations.
	 *
	 * With access checks, for images the current user picked in the block editor, images that are not image or video
	 * attachments, or that the user can't access, are skipped, and unsynced images are only uploaded if the
	 * user can upload files. Without them, for images the site itself delivers (e.g. on WooCommerce product
	 * pages, for any visitor), every image is used and unsynced ones are uploaded on demand.
	 *
	 * @param array|int[]|array[] $images       An array of image IDs or a multi-dimensional array with url and id keys.
	 * @param bool                $check_access Whether to check the current user's access to each image.
	 *
	 * @return array
	 */
	public function get_image_data( array $images, $check_access = false ) {
		$image_data = array();

		foreach ( $images as $index => $image ) {
			$image_id = $this->get_image_id( $image );

			if ( ! $image_id || ( $check_access && ! $this->can_access_image( $image_id ) ) ) {
				continue;
			}

			$transformations = null;
			$data            = array();

			// Send back the attachment id.
			$data['attachmentId'] = $image_id;

			// Fetch the public id by either syncing NOW or getting the current public id.
			if ( ! $this->media->has_public_id( $image_id ) ) {
				// Syncing uploads the asset to Cloudinary, so it requires the capability to upload files.
				if ( $check_access && ! current_user_can( 'upload_files' ) ) {
					continue;
				}

				$res = $this->media->sync->managers['upload']->upload_asset( $image_id );

				if ( is_wp_error( $res ) ) {
					// Skip and move on to the next image as this is unlikely to get synced.
					continue;
				}
			}
			// If synced now, the ID will be available in the meta.
			$data['publicId'] = $this->media->get_public_id( $image_id, true );

			// The gallery widget treats an asset as an image unless told otherwise.
			$media_type = $this->get_widget_media_type( $image_id );
			if ( $media_type ) {
				$data['mediaType'] = $media_type;
			}

			$transformations = $this->media->get_transformations( $image_id );
			if ( $transformations ) {
				$data['transformation'] = array( 'transformation' => $transformations );
			}

			// Add to output array.
			$image_data[] = $data;
		}

		return $image_data;
	}

	/**
	 * Get the gallery widget media type of an attachment.
	 *
	 * @param int $attachment_id The attachment ID.
	 *
	 * @return string|null The media type, or null for images, which are the widget's default.
	 */
	protected function get_widget_media_type( $attachment_id ) {
		$mime_type = (string) get_post_mime_type( $attachment_id );

		if ( self::GALLERY_GLB_MIME_TYPE === $mime_type ) {
			return '3d';
		}

		return 0 === strpos( $mime_type, 'video/' ) ? 'video' : null;
	}

	/**
	 * Get the image ID from an image passed to get_image_data().
	 *
	 * @param mixed $image An image ID, or an array with an id key.
	 *
	 * @return int The image ID, or 0 if it's not a positive integer.
	 */
	protected function get_image_id( $image ) {
		if ( is_array( $image ) ) {
			$image = isset( $image['id'] ) ? $image['id'] : 0;
		}

		// Only integers and integer strings: filter_var() would also accept booleans.
		if ( ! is_int( $image ) && ! is_string( $image ) ) {
			return 0;
		}

		return (int) filter_var( $image, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	}

	/**
	 * Check if the current user can access an image or video in the gallery block.
	 *
	 * The attachment must be an image or a video, which is all the gallery shows. The `image/` prefix also
	 * covers 3D models (Gallery::GALLERY_GLB_MIME_TYPE), which the gallery supports: keep it as a prefix.
	 *
	 * Users who can upload files can pick any attachment in the Media Library, whatever post it's attached
	 * to, so they can access any image or video. Other users can only access the ones they can read.
	 *
	 * @param int $image_id The attachment ID.
	 *
	 * @return bool
	 */
	protected function can_access_image( $image_id ) {
		if ( 'attachment' !== get_post_type( $image_id ) ) {
			return false;
		}

		$mime_type = (string) get_post_mime_type( $image_id );

		if ( 0 !== strpos( $mime_type, 'image/' ) && 0 !== strpos( $mime_type, 'video/' ) ) {
			return false;
		}

		return current_user_can( 'upload_files' ) || current_user_can( 'read_post', $image_id );
	}

	/**
	 * This rest endpoint handler will fetch the public_id and transformations off of a list of images.
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_cloudinary_image_data( \WP_REST_Request $request ) {
		$request_body = json_decode( $request->get_body(), true );

		if ( empty( $request_body['images'] ) || ! is_array( $request_body['images'] ) ) {
			return new \WP_Error( 'cloudinary_invalid_images', 'The "images" key must be present in the request body, as an array.', array( 'status' => 400 ) );
		}

		$image_data = $this->get_image_data( $request_body['images'], true );

		return new \WP_REST_Response( $image_data );
	}

	/**
	 * Add endpoints to the \Cloudinary\REST_API::$endpoints array.
	 *
	 * @param array $endpoints Endpoints from the filter.
	 *
	 * @return array
	 */
	public function rest_endpoints( $endpoints ) {

		$endpoints['image_data'] = array(
			'method'              => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'rest_cloudinary_image_data' ),
			'args'                => array(),
			'permission_callback' => function () {
				return Utils::user_can( 'add_gallery', 'edit_posts' );
			},
		);

		return $endpoints;
	}

	/**
	 * Add settings to pages.
	 *
	 * @param array $pages The pages to add to.
	 *
	 * @return array
	 */
	public function register_settings( $pages ) {

		$pages['gallery'] = array(
			'page_title'          => __( 'Gallery settings', 'cloudinary' ),
			'menu_title'          => __( 'Gallery settings', 'cloudinary' ),
			'priority'            => 5,
			'requires_connection' => true,
			'sidebar'             => true,
		);

		$panel = array(
			'type'        => 'panel',
			'title'       => __( 'Gallery Settings', 'cloudinary' ),
			'option_name' => 'gallery',
		);

		if ( WooCommerceGallery::woocommerce_active() ) {
			$panel[] = array(
				'type' => 'group',
				array(
					'type'         => 'on_off',
					'slug'         => 'gallery_woocommerce_enabled',
					'title'        => __( 'Replace WooCommerce Gallery', 'cloudinary' ),
					'tooltip_text' => __( 'Replace the default WooCommerce gallery with the Cloudinary Gallery on product pages.', 'cloudinary' ),
				),
			);
		} else {
			$panel[] = array(
				array(
					'type'    => 'tag',
					'element' => 'h3',
					'content' => __( 'Cloudinary Gallery block defaults', 'cloudinary' ),
				),
				array(
					'content' => __(
						'The Cloudinary Gallery is available as a new block type which can be inserted to any post or page. Note, this is not available when using the classic editor.',
						'cloudinary'
					),
				),
			);
		}

		// The `js/gallery.js` app script is enqueued in `enqueue_admin_scripts()`
		// with its generated asset dependencies. Adding a `script` here would
		// enqueue the same file under a second handle, executing the bundle twice
		// and calling `createRoot()` twice on the same container.
		$panel[] = array(
			'type' => 'react',
			'slug' => 'gallery_config',
		);

		$panel[] = array(
			'type'  => 'info_box',
			'icon'  => $this->plugin->dir_url . 'css/images/academy-icon.svg',
			'title' => __( 'Need help?', 'cloudinary' ),
			'text'  => sprintf(
				// Translators: The HTML for opening and closing link tags.
				__(
					'Watch free lessons on how to use the Gallery Settings in the %1$sCloudinary Academy%2$s.',
					'cloudinary'
				),
				'<a href="https://training.cloudinary.com/learn/course/introduction-to-cloudinary-for-wordpress-administrators-70-minute-course-1h85/lessons/using-cloudinary-for-product-galleries-in-woocommerce-and-page-content-906?page=1" target="_blank" rel="noopener noreferrer">',
				'</a>'
			),
		);

		$pages['gallery']['settings'] = array(
			$panel,
		);

		return $pages;
	}

	/**
	 * Inits the cloudinary gallery using block attributes.
	 *
	 * @param string $content The post content.
	 * @param array  $block   Block data.
	 *
	 * @return string
	 */
	public function prepare_block_render( $content, $block ) {
		if ( 'cloudinary/gallery' !== $block['blockName'] ) {
			return $content;
		}

		// Ensure library is enqueued. Deals with archive pages that render the content.
		$this->enqueue_gallery_library();

		$attributes = Utils::expand_dot_notation( $block['attrs'], '_' );
		$attributes = array_merge( self::$default_config, $attributes );

		// Gallery without images. Don't render.
		if ( empty( $attributes['selectedImages'] ) ) {
			return $content;
		}

		$attributes['mediaAssets'] = array();
		foreach ( $attributes['selectedImages'] as $attachment ) {
			$attachment = $this->contextualize_asset( $attachment );

			// Since the gallery widget uses public ID's, if an attachment is deleted, it can still remain working in a gallery.
			if ( ! wp_get_attachment_url( $attachment['attachmentId'] ) ) {
				continue;
			}

			// Also covers 3D models and videos saved in a block without their media type.
			$media_type = $this->get_widget_media_type( $attachment['attachmentId'] );
			if ( $media_type ) {
				$attachment['mediaType'] = $media_type;
			}

			$transformations = $this->media->get_transformations( $attachment['attachmentId'] );
			if ( ! empty( $transformations ) ) {
				$attachment['transformation'] = array( 'transformation' => $transformations );
			}
			$attributes['mediaAssets'][] = $attachment;
		}

		$attributes = array_merge( $attributes, $this->get_delivery_config() );

		if ( ! empty( $attributes['customSettings'] ) ) {
			if ( is_string( $attributes['customSettings'] ) && ! is_admin() ) {
				$attributes['customSettings'] = json_decode( $attributes['customSettings'], true );
			}
			$attributes = wp_parse_args( $attributes['customSettings'], $attributes );
		}

		unset( $attributes['selectedImages'], $attributes['customSettings'] );

		$attributes['queryParam'] = 'AA';

		ob_start();
		?>
		<script>
			window.addEventListener( 'load', function() {
				if ( cloudinary && cloudinary.galleryWidget ) {
					var attributes = <?php echo wp_json_encode( $attributes ); ?>;
					attributes.container = '.' + attributes.container;
					cloudinary.galleryWidget( attributes ).render();
				}
			}, false );
		</script>
		<?php

		return $content . ob_get_clean();
	}

	/**
	 * Swap a gallery asset for its contextualized attachment (e.g. the translation of the
	 * attachment for the current language), so that the gallery delivers the same asset
	 * WordPress would deliver in that context.
	 *
	 * The asset is left untouched when there is no contextualized attachment, or when it can't
	 * be delivered from Cloudinary yet. That follows the same rule as the rest of the delivery
	 * (Media::cloudinary_id()), which also queues the attachment for sync when needed.
	 *
	 * @param array $attachment The gallery asset, as stored in the block attributes.
	 *
	 * @return array
	 */
	protected function contextualize_asset( $attachment ) {
		if ( empty( $attachment['attachmentId'] ) ) {
			return $attachment;
		}

		$attachment_id = (int) $attachment['attachmentId'];

		/** This filter is documented in php/class-delivery.php */
		$contextualized_id = (int) apply_filters( 'cloudinary_contextualized_post_id', $attachment_id );

		if ( empty( $contextualized_id ) || $contextualized_id === $attachment_id ) {
			return $attachment;
		}

		if ( empty( $this->media->cloudinary_id( $contextualized_id ) ) ) {
			return $attachment;
		}

		$attachment['attachmentId'] = $contextualized_id;
		$attachment['publicId']     = $this->media->get_public_id( $contextualized_id, true );

		// The stored transformations and media type belong to the original attachment; they get rebuilt for the new one.
		unset( $attachment['transformation'], $attachment['mediaType'] );

		return $attachment;
	}

	/**
	 * Maybe decode the gallery configuration.
	 * This has historical reasons, as it was used to be stored as encoded information.
	 *
	 * @param array|string $config The configuration for the gallery.
	 *
	 * @return array
	 */
	protected function maybe_decode_config( $config ) {
		if ( ! is_array( $config ) ) {
			$config = json_decode( $config, true );
		}

		return $config;
	}

	/**
	 * Maybe enqueue gallery scripts.
	 *
	 * @return bool
	 */
	protected function maybe_enqueue_scripts() {
		$can = false;

		// Can if front end and have the block.
		if (
			has_block( 'cloudinary/gallery' )
			&&
			! is_admin()
		) {
			$can = true;
		}

		// Can on back end on block editor and gallery settings page.
		if ( is_admin() && function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if (
				! is_null( $screen )
				&& (
					'cloudinary_page_cloudinary_gallery' === $screen->id || $screen->is_block_editor()
				)
			) {
				$can = true;
			}
		}

		/**
		 * Filter the enqueue of gallery script.
		 *
		 * @param bool $can Default value.
		 *
		 * @return bool
		 */
		$can = apply_filters( 'cloudinary_enqueue_gallery_script', $can );

		return $can;
	}

	/**
	 * Allow GLB files to be uploaded.
	 *
	 * @param array $mimes The mime types.
	 *
	 * @return array
	 */
	public function add_glb_mime( $mimes ) {
		$mimes['glb'] = self::GALLERY_GLB_MIME_TYPE;

		return $mimes;
	}

	/**
	 * Pass the GLB file type check.
	 *
	 * @param array  $file_data The file data.
	 * @param string $file      The file.
	 * @param string $filename  The filename.
	 *
	 * @return array
	 */
	public function pass_glb_filetype_check( $file_data, $file, $filename ) {
		if ( 'glb' === pathinfo( $filename, PATHINFO_EXTENSION ) ) {
			$file_data['ext']  = 'glb';
			$file_data['type'] = self::GALLERY_GLB_MIME_TYPE;
		}

		return $file_data;
	}

	/**
	 * Allow GLB files to be uploaded to Cloudinary.
	 *
	 * @param array $types The allowed extensions.
	 *
	 * @return array
	 */
	public function allow_glb_for_cloudinary( $types ) {
		$types[] = 'glb';

		return $types;
	}

	/**
	 * Allow GLB files to be delivered from Cloudinary.
	 *
	 * @param bool $is Whether the file is deliverable.
	 * @param int  $attachment_id The attachment ID.
	 *
	 * @return bool
	 */
	public function allow_glb_delivery_from_cloudinary( $is, $attachment_id ) {
		if ( self::GALLERY_GLB_MIME_TYPE === get_post_mime_type( $attachment_id ) ) {
			$is = true;
		}

		return $is;
	}

	/**
	 * Replace image urls from .glb to .png.
	 *
	 * This allows the GLB files to be served as PNG files in the image context.
	 *
	 * @param string $url The URL.
	 * @param int    $attachment_id The attachment ID.
	 *
	 * @return string
	 */
	public function admin_replace_glb_url( $url, $attachment_id ) {
		if ( ! is_admin() ) {
			return $url;
		}

		if ( self::GALLERY_GLB_MIME_TYPE === get_post_mime_type( $attachment_id ) ) {
			$url = str_replace( '.glb', '.png', $url );
		}
		return $url;
	}

	/**
	 * We pretend that GLB files are images with dimensions of 512x512.
	 *
	 * This allows WordPress to correctly render the GLB files as images in the media library.
	 *
	 * @param array $metadata The attachment metadata.
	 * @param int   $attachment_id The attachment ID.
	 *
	 * @return array
	 */
	public function inject_glb_metadata( $metadata, $attachment_id ) {
		if ( self::GALLERY_GLB_MIME_TYPE === get_post_mime_type( $attachment_id ) ) {
			$metadata['width']  = 512;
			$metadata['height'] = 512;
		}
		return $metadata;
	}

	/**
	 * Setup hooks for the gallery.
	 */
	public function setup_hooks() {
		add_filter( 'cloudinary_api_rest_endpoints', array( $this, 'rest_endpoints' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'block_editor_scripts_styles' ) );
		add_action( 'enqueue_block_assets', array( $this, 'block_editor_styles' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_gallery_library' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
		add_filter( 'render_block', array( $this, 'prepare_block_render' ), 10, 2 );
		add_filter( 'cloudinary_admin_pages', array( $this, 'register_settings' ) );

		/**
		 * Filter to allow GLB 3D model files to be uploaded.
		 *
		 * WARNING: This is an experimental hook. The only place where GLB files can be used
		 *          is in the Cloudinary Gallery block.
		 *
		 * @hook   cloudinary_allow_glb_upload
		 * @since  3.2.6
		 *
		 * @param bool $allow_glb_upload Whether to allow GLB files to be uploaded.
		 *
		 * @return bool
		 */
		if ( apply_filters( 'cloudinary_allow_glb_upload', false ) ) {
			add_filter( 'upload_mimes', array( $this, 'add_glb_mime' ), 20, 1 ); // phpcs:ignore WordPressVIPMinimum.Hooks.RestrictedHooks.upload_mimes
			add_filter( 'wp_check_filetype_and_ext', array( $this, 'pass_glb_filetype_check' ), 10, 3 );
			add_filter( 'cloudinary_allowed_extensions', array( $this, 'allow_glb_for_cloudinary' ) );
			add_filter( 'cloudinary_is_deliverable', array( $this, 'allow_glb_delivery_from_cloudinary' ), 10, 2 );
			add_filter( 'wp_get_attachment_url', array( $this, 'admin_replace_glb_url' ), 11, 2 );
			add_filter( 'wp_generate_attachment_metadata', array( $this, 'inject_glb_metadata' ), 10, 2 );
		}
	}
}
