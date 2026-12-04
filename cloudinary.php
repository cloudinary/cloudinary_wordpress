<?php
/**
 * Plugin Name: Cloudinary
 * Plugin URI: https://cloudinary.com/documentation/wordpress_integration
 * Description: With the Cloudinary plugin, you can upload and manage your media assets in the cloud, then deliver them to your users through a fast content delivery network, improving your website’s loading speed and overall user experience. Apply multiple transformations and take advantage of a full digital asset management solution without leaving WordPress.
 * Version: STABLETAG
 * Requires at least: 6.3
 * Requires PHP: 7.4
 * Author:  Cloudinary Ltd., XWP
 * Author URI: https://cloudinary.com/
 * License: GPLv2+
 * License URI: http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain: cloudinary
 * Domain Path: /languages
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, version 2 or, at
 * your discretion, any later version, as published by the Free
 * Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin St, Fifth Floor, Boston, MA 02110-1301 USA
 *
 * @package Cloudinary
 */

namespace Cloudinary;

use WP_CLI;

// Define Cloudinary Constants.
define( 'CLDN_CORE', __FILE__ );
define( 'CLDN_PATH', plugin_dir_path( __FILE__ ) );

if ( '' === version_requirement_text() ) {
	require_once __DIR__ . '/instance.php';
	register_activation_hook( __FILE__, array( 'Cloudinary\Utils', 'install' ) );
	register_deactivation_hook( __FILE__, array( 'Cloudinary\Analytics', 'record_deactivation' ) );
} else { // phpcs:ignore Universal.ControlStructures.DisallowLonelyIf.Found
	if ( defined( 'WP_CLI' ) ) {
		WP_CLI::warning( version_requirement_text() );
	} else {
		add_action( 'admin_notices', __NAMESPACE__ . '\php_version_error' );
	}
}

/**
 * Admin notice for incompatible versions of PHP or WordPress.
 */
function php_version_error() {
	if ( function_exists( 'wp_admin_notice' ) ) {
		wp_admin_notice( esc_html( version_requirement_text() ), array( 'type' => 'error' ) );

		return;
	}

	printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( version_requirement_text() ) );
}

/**
 * String describing the minimum PHP version.
 *
 * @return string
 */
function php_version_text() {
	return __( 'Cloudinary plugin error: Your version of PHP is too old to run this plugin. You must be running PHP 7.4 or higher.', 'cloudinary' );
}

/**
 * String describing the minimum WordPress version.
 *
 * The plugin header only stops activation from the admin. Sites that update with Composer or a
 * zip file still load the plugin, so this check stops it before it calls newer core APIs.
 *
 * @return string
 */
function wp_version_text() {
	return __( 'Cloudinary plugin error: Your version of WordPress is too old to run this plugin. You must be running WordPress 6.3 or higher.', 'cloudinary' );
}

/**
 * Get the message for the first version requirement that is not met.
 *
 * @return string An empty string when all requirements are met.
 */
function version_requirement_text() {
	if ( version_compare( phpversion(), '7.4', '<' ) ) {
		return php_version_text();
	}

	if ( version_compare( get_bloginfo( 'version' ), '6.3', '<' ) ) {
		return wp_version_text();
	}

	return '';
}
