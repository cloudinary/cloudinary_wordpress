<?php
/**
 * Analytics class for Cloudinary.
 *
 * Phase 1 POC: custom-events framework that emits activation-funnel events to
 * the Cloudinary analytics collector. This component provides the transport
 * (server-side, fail-silent), the global parameter envelope, and a REST bridge
 * for client-side events. The funnel events themselves are wired in a later PR.
 *
 * @package Cloudinary
 */

namespace Cloudinary;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Analytics.
 *
 * Sends custom analytics events to the Cloudinary custom-events collector.
 *
 * @package Cloudinary
 */
class Analytics {

	/**
	 * Holds the plugin instance.
	 *
	 * @var Plugin
	 */
	protected $plugin;

	/**
	 * Memoized per-request session identifier.
	 *
	 * @var string|null
	 */
	protected $session_id = null;

	/**
	 * The internal REST route that the client-side bridge posts events to.
	 *
	 * @var string
	 */
	protected static $rest_route = 'events';

	/**
	 * Constant source value attached to every event.
	 *
	 * @var string
	 */
	const SOURCE = 'wordpress_plugin';

	/**
	 * Initiate the analytics component.
	 *
	 * @param Plugin $plugin Instance of the plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;

		add_filter( 'cloudinary_api_rest_endpoints', array( $this, 'rest_endpoints' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_script_data' ) );
		add_action( 'admin_init', array( $this, 'maybe_send_smoke_event' ) );
		add_action( 'admin_init', array( $this, 'maybe_send_pending_activation' ) );
		add_action( 'admin_init', array( $this, 'maybe_send_feature_snapshot' ) );
		add_action( 'admin_init', array( $this, 'maybe_mark_ever_connected' ) );
		add_action( 'cloudinary_uploaded_asset', array( $this, 'maybe_first_api_consumption' ), 10, 2 );
	}

	/**
	 * Option/transient keys used by the activation funnel.
	 */
	const PENDING_ACTIVATION = '_cloudinary_pending_activation';
	const LAST_ACTIVE        = '_cloudinary_last_active';
	const FIRST_API_FLAG     = '_cloudinary_first_api_emitted';

	/**
	 * Option key marking that the site has connected to Cloudinary at least
	 * once. Kept through disconnects and deactivation; removed by the
	 * plugin's uninstall clean-up.
	 */
	const EVER_CONNECTED = '_cloudinary_ever_connected';

	/**
	 * Option key holding the plugin version last installed or activated, which
	 * the next activation compares against. Unlike `db_version`, the schema
	 * version, it follows downgrades too.
	 */
	const INSTALLED_VERSION = '_cloudinary_installed_version';

	/**
	 * Option key marking the feature-config snapshot as sent (per cloud_name).
	 */
	const FEATURE_SNAPSHOT_FLAG = '_cloudinary_feature_snapshot_emitted';

	/**
	 * Allowlist of feature settings whose values may be emitted, per settings
	 * page, mapped to how each value is normalised before it leaves the site.
	 *
	 * Anything not listed here is never sent as a value. Free-text fields are
	 * reduced to a presence boolean, since they can hold public IDs, overlay
	 * text or URLs.
	 *
	 * - bool:       `on`/`off` toggle → true/false.
	 * - int:        numeric field → int.
	 * - enum:       select/radio → the value when it is one of the setting's
	 *               own options, `other` when it isn't.
	 * - css_length: free-text CSS length → the length, lowercased, or dropped
	 *               when it is anything else.
	 * - presence:   free text → whether it is non-empty.
	 * - crops:      per-size crop map → number of sizes with a custom crop.
	 * - derived:    not sent as stored; get_feature_snapshot() works the value
	 *               out from other settings.
	 */
	const FEATURE_SETTINGS = array(
		'image_settings' => array(
			'image_delivery'     => 'bool',
			'image_optimization' => 'bool',
			'image_format'       => 'enum',
			'image_quality'      => 'enum',
			'image_freeform'     => 'presence',
			'svg_support'        => 'bool',
			'crop_sizes'         => 'crops',
		),
		'lazy_loading'   => array(
			'use_lazy_load'    => 'bool',
			'lazy_threshold'   => 'css_length',
			'lazy_placeholder' => 'enum',
			'lazy_animate'     => 'bool',
			'dpr'              => 'enum',
		),
		'responsive'     => array(
			'enable_breakpoints' => 'bool',
			'pixel_step'         => 'int',
			'breakpoints'        => 'derived',
			'max_width'          => 'int',
			'min_width'          => 'int',
		),
		'video_settings' => array(
			'video_delivery'          => 'bool',
			'video_player'            => 'enum',
			'adaptive_streaming'      => 'bool',
			'adaptive_streaming_mode' => 'enum',
			'video_controls'          => 'bool',
			'video_loop'              => 'bool',
			'video_autoplay_mode'     => 'enum',
			'video_optimization'      => 'bool',
			'video_format'            => 'enum',
			'video_quality'           => 'enum',
			'video_freeform'          => 'presence',
		),
	);

	/**
	 * Normalises a feature setting value for emission.
	 *
	 * @param string $page  The settings page slug the setting belongs to.
	 * @param string $key   The setting slug.
	 * @param mixed  $value The raw setting value.
	 *
	 * @return bool|int|string|null The normalised value, or null when the
	 *                              setting is not allowlisted for that page or
	 *                              its value is missing or unusable.
	 */
	public function normalize_feature_value( $page, $key, $value ) {
		if ( ! isset( self::FEATURE_SETTINGS[ $page ][ $key ] ) || null === $value ) {
			return null;
		}

		switch ( self::FEATURE_SETTINGS[ $page ][ $key ] ) {
			case 'bool':
				return 'on' === $value || true === $value;
			case 'int':
				return is_numeric( $value ) ? (int) $value : null;
			case 'css_length':
				$value = is_string( $value ) ? trim( $value ) : '';

				$value = strtolower( $value );

				return preg_match( '/^\d+(\.\d+)?(px|%|r?em|vh|vw)?$/', $value ) ? $value : null;
			case 'presence':
				return is_string( $value ) && '' !== trim( $value );
			case 'crops':
				// Each size maps to '' (default crop), '--' (crop disabled) or
				// a custom transformation string.
				if ( ! is_array( $value ) ) {
					return 0;
				}

				return count(
					array_filter(
						$value,
						static function ( $crop ) {
							return is_string( $crop ) && '' !== trim( $crop ) && '--' !== $crop;
						}
					)
				);
			case 'enum':
				// Select and radio values are only sanitised as text, and
				// filters can return anything, so only known options are sent.
				if ( ! is_scalar( $value ) ) {
					return null;
				}
				$options = $this->plugin->settings->get_setting( $key )->get_param( 'options' );

				return is_array( $options ) && array_key_exists( (string) $value, $options ) ? (string) $value : 'other';
			default:
				return null;
		}
	}

	/**
	 * Emits the one-time `feature_config_snapshot` adoption baseline.
	 *
	 * Captures the full state of the delivery features, including those left
	 * at their defaults, for sites that never save their settings. Sent on the
	 * first admin page load by an administrator once the site is connected,
	 * then again whenever the connected cloud_name changes (only the last one
	 * is kept, so switching A → B → A sends three). That covers wizard
	 * setups, sites connected through the `CLOUDINARY_CONNECTION_STRING`
	 * constant, existing installs upgrading to this version, and account
	 * switches.
	 *
	 * The `trigger` param tells the two cases apart:
	 *
	 * - `setup`:   the site was installed, or seen unconnected, by a version
	 *              that sends the snapshot, then connected (or switched
	 *              account). The flag holds an empty string until then.
	 * - `upgrade`: the site was already connected the first time a version
	 *              that sends the snapshot ran, so the flag was never set.
	 *
	 * A site connected through the constant before any admin page loads is
	 * only recognised as a setup on a fresh install. Subsites of a network
	 * activation report `upgrade` instead. So can a site whose
	 * unconnected admin load writes the "not set up" marker while another
	 * admin load, already connected, is claiming the send: that request
	 * cached the flag as missing, so its add_option() overwrites the marker.
	 *
	 * @return void
	 */
	public function maybe_send_feature_snapshot() {
		// `admin_init` also runs for admin-ajax requests, including logged-out
		// ones, and for non-admin users visiting their profile.
		if ( wp_doing_ajax() || ! Utils::user_can( 'analytics', 'manage_options' ) ) {
			return;
		}

		// Autoloaded, so once the flag is stored this check costs no query.
		// It isn't stored while a connected site has analytics disabled, so
		// the snapshot is still sent with the right trigger once they are
		// enabled: each admin load then runs one option query.
		$sent = get_option( self::FEATURE_SNAPSHOT_FLAG );

		$connect = $this->plugin->get_component( 'connect' );
		$cloud   = $connect && $connect->is_connected() ? (string) $connect->get_cloud_name() : '';
		if ( '' === $cloud ) {
			if ( false === $sent ) {
				// Remembers the site as not yet set up, so connecting it later
				// counts as a setup rather than an upgrade.
				add_option( self::FEATURE_SNAPSHOT_FLAG, '', '', true );
			}
			return;
		}

		if ( $sent === $cloud || ! $this->is_enabled() ) {
			return;
		}

		// Only one of several concurrent requests sends: add_option() upserts
		// and update_option() updates, and a request writing the same cloud
		// name as an earlier one changes no row, so it gets false back.
		$claimed = false === $sent
			? add_option( self::FEATURE_SNAPSHOT_FLAG, $cloud, '', true )
			: update_option( self::FEATURE_SNAPSHOT_FLAG, $cloud, true );
		if ( ! $claimed ) {
			return;
		}

		$params            = $this->get_feature_snapshot();
		$params['trigger'] = false === $sent ? 'upgrade' : 'setup';

		$this->track( 'feature_config_snapshot', 'features', null, $params );
	}

	/**
	 * Reads the current, normalised value of every allowlisted feature setting.
	 *
	 * @return array
	 */
	public function get_feature_snapshot() {
		$snapshot = array();
		foreach ( self::FEATURE_SETTINGS as $page => $settings ) {
			foreach ( array_keys( $settings ) as $key ) {
				$value = $this->normalize_feature_value( $page, $key, $this->plugin->settings->get_value( $key ) );
				if ( null !== $value ) {
					$snapshot[ $key ] = $value;
				}
			}
		}

		// "Max images" is only ever what the settings page derives from the
		// other responsive fields, and is stored only once that page is saved.
		$snapshot['breakpoints'] = $this->get_breakpoint_count();

		return $snapshot;
	}

	/**
	 * Counts the responsive image widths, as the settings page shows them in
	 * "Max images" (see `breakpoints-preview.js`): from the max width down to
	 * the min width, one image per breakpoint distance.
	 *
	 * @return int
	 */
	public function get_breakpoint_count() {
		$settings = $this->plugin->settings;
		$max      = (int) $settings->get_value( 'max_width' );
		$min      = (int) $settings->get_value( 'min_width' );
		$step     = (int) $settings->get_value( 'pixel_step' );

		// The same fallbacks as the settings page.
		if ( $max < 1 ) {
			$max = (int) $this->plugin->get_component( 'media' )->default_max_width();
		}
		if ( $min < 1 ) {
			$min = 100;
		}
		if ( $step < 1 ) {
			$step = 50;
		}

		return $max < $min ? 1 : 1 + (int) floor( ( $max - $min ) / $step );
	}

	/**
	 * Records the activation type on plugin activation (funnel step 1).
	 *
	 * Runs from `Utils::install`, which both the activation hook and the
	 * `cloudinary_version_upgrade` action call: the latter is how a normal
	 * update, which doesn't fire the activation hook, is reported as an
	 * upgrade. Detects the activation type, then stashes a transient that the
	 * next admin load turns into a `plugin_activated` event — by which point
	 * the full mandatory params and `session_id` are available.
	 *
	 * The type compares the current version against the one last recorded
	 * here, or, on sites that haven't recorded one yet, `db_version`:
	 *
	 * - `upgrade` / `downgrade`: the recorded version is older / newer.
	 * - `reactivation`: same version, and the site has connected to
	 *   Cloudinary before.
	 * - `fresh_install`: anything else. The recorded version survives
	 *   deactivation and deleting the plugin from the Plugins screen, so a
	 *   site that never connected is a new user even when it has one.
	 *
	 * On a network activation the hook runs once, for the main site, so the
	 * type reflects the main site only.
	 *
	 * @return void
	 */
	public static function stash_activation() {
		try {
			$current        = get_plugin_instance()->version;
			$installed      = get_option( self::INSTALLED_VERSION );
			$ever_connected = self::has_ever_connected();

			if ( empty( $installed ) ) {
				// Sites from before the version was recorded here.
				$installed = get_option( Sync::META_KEYS['db_version'] );
			}

			if ( empty( $installed ) ) {
				$type     = 'fresh_install';
				$previous = null;
			} elseif ( version_compare( $installed, $current, '<' ) ) {
				$type     = 'upgrade';
				$previous = $installed;
			} elseif ( version_compare( $installed, $current, '>' ) ) {
				$type     = 'downgrade';
				$previous = $installed;
			} elseif ( $ever_connected ) {
				$type     = 'reactivation';
				$previous = $installed;
			} else {
				$type     = 'fresh_install';
				$previous = null;
			}

			if ( 'fresh_install' === $type ) {
				// A fresh install's first feature snapshot is a setup, even
				// when it is connected through the constant from the start.
				add_option( self::FEATURE_SNAPSHOT_FLAG, '', '', true );
			}

			$days_since_last_active = null;
			if ( 'reactivation' === $type ) {
				$last = (int) get_option( self::LAST_ACTIVE );
				if ( $last > 0 ) {
					$days_since_last_active = (int) floor( ( time() - $last ) / DAY_IN_SECONDS );
				}
			}

			set_transient(
				self::PENDING_ACTIVATION,
				array(
					'activation_type'        => $type,
					'previous_version'       => $previous,
					'new_version'            => $current,
					'days_since_last_active' => $days_since_last_active,
					'ever_connected'         => $ever_connected,
				),
				DAY_IN_SECONDS
			);

			// Only read on the next activation.
			update_option( self::INSTALLED_VERSION, $current, false );
		} catch ( \Throwable $e ) {
			// Fail silent: activation must never break.
			return;
		}
	}

	/**
	 * Whether the site has connected to Cloudinary at least once.
	 *
	 * Runs from the activation hook, before the components are set up, so it
	 * only reads options and constants. Besides the marker, it accepts the
	 * signs a site that connected before the marker existed can leave, and
	 * which survive a disconnect where noted:
	 *
	 * - a stored connection signature (removed on disconnect);
	 * - the cloud name the feature snapshot or first upload was sent for
	 *   (kept on disconnect);
	 * - the `CLOUDINARY_CONNECTION_STRING` constant, whose connection is
	 *   never stored.
	 *
	 * @return bool
	 */
	public static function has_ever_connected() {
		return (bool) get_option( self::EVER_CONNECTED )
			|| defined( 'CLOUDINARY_CONNECTION_STRING' )
			|| (bool) get_option( Connect::META_KEYS['signature'] )
			|| (bool) get_option( self::FEATURE_SNAPSHOT_FLAG )
			|| (bool) get_option( self::FIRST_API_FLAG );
	}

	/**
	 * Records that the site has connected to Cloudinary, so that a later
	 * reactivation is told apart from a new user's install.
	 *
	 * Runs on every admin load, independently of the analytics switch, since
	 * nothing leaves the site. The connection state is already in memory and
	 * the marker is autoloaded once stored, so this costs at most one query,
	 * once per site: on the first connected load, while the marker is
	 * missing.
	 *
	 * @return void
	 */
	public function maybe_mark_ever_connected() {
		$connect = $this->plugin->get_component( 'connect' );
		if ( ! $connect || ! $connect->is_connected() || get_option( self::EVER_CONNECTED ) ) {
			return;
		}

		add_option( self::EVER_CONNECTED, 1, '', true );
	}

	/**
	 * Persists a last-active timestamp on deactivation.
	 *
	 * Feeds `days_since_last_active` on the next reactivation. Runs from the
	 * deactivation hook.
	 *
	 * @return void
	 */
	public static function record_deactivation() {
		update_option( self::LAST_ACTIVE, time(), false );
	}

	/**
	 * Emits the stashed `plugin_activated` event on the next admin load.
	 *
	 * @return void
	 */
	public function maybe_send_pending_activation() {
		// Leave the stash intact if emission is disabled, so the event is not
		// consumed-and-dropped and can still be sent on a later admin load.
		if ( ! $this->is_enabled() ) {
			return;
		}
		$pending = get_transient( self::PENDING_ACTIVATION );
		if ( empty( $pending ) || ! is_array( $pending ) ) {
			return;
		}
		delete_transient( self::PENDING_ACTIVATION );

		$params = array(
			'activation_type' => $pending['activation_type'],
			'new_version'     => $pending['new_version'],
		);
		if ( ! empty( $pending['previous_version'] ) ) {
			$params['previous_version'] = $pending['previous_version'];
		}
		if ( isset( $pending['days_since_last_active'] ) ) {
			$params['days_since_last_active'] = $pending['days_since_last_active'];
		}
		if ( isset( $pending['ever_connected'] ) ) {
			$params['ever_connected'] = (bool) $pending['ever_connected'];
		}

		$this->track( 'plugin_activated', 'activation_funnel', 1, $params );
	}

	/**
	 * Emits the one-time `first_api_consumption` activation marker (funnel step 9).
	 *
	 * Hooked to `cloudinary_uploaded_asset`, which fires after an asset upload.
	 * Emitted once on the first successful upload, then suppressed.
	 *
	 * @param int             $attachment_id The attachment ID.
	 * @param array|\WP_Error $result       The upload result.
	 *
	 * @return void
	 */
	public function maybe_first_api_consumption( $attachment_id, $result ) {
		if ( empty( $result ) || is_wp_error( $result ) ) {
			return;
		}

		// One-time per account: suppress only if already sent for this cloud_name
		// (so a switched/added account re-emits).
		$connect = $this->plugin->get_component( 'connect' );
		$cloud   = $connect ? (string) $connect->get_cloud_name() : '';
		if ( get_option( self::FIRST_API_FLAG ) === $cloud ) {
			return;
		}
		update_option( self::FIRST_API_FLAG, $cloud, false );

		$asset_type = '';
		if ( ! empty( $result['resource_type'] ) ) {
			$asset_type = $result['resource_type'];
		}

		$this->track(
			'first_api_consumption',
			'activation_funnel',
			9,
			array(
				// This hook fires only for uploads (cloudinary_uploaded_asset); a
				// non-error result implies HTTP 2xx — the action does not surface
				// the raw status code.
				'api_endpoint' => 'upload',
				'http_status'  => 200,
				'asset_type'   => $asset_type,
			)
		);
	}

	/**
	 * Whether analytics emission is enabled.
	 *
	 * Master switch so the transport can be disabled site-wide without removing
	 * any instrumentation.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		/**
		 * Filter whether the plugin emits custom analytics events.
		 *
		 * @hook  cloudinary_analytics_enabled
		 * @since 3.3.5
		 *
		 * @param bool $enabled Whether analytics are enabled.
		 *
		 * @return bool
		 */
		return (bool) apply_filters( 'cloudinary_analytics_enabled', true );
	}

	/**
	 * Tracks a custom analytics event.
	 *
	 * Fail-silent: a collector outage or any error never affects wp-admin.
	 *
	 * @param string   $event_name  The snake_case event identifier.
	 * @param string   $category    The event category (funnel/category).
	 * @param int|null $funnel_step Ordinal step within a funnel, or null.
	 * @param array    $params      Event-specific flat params.
	 *
	 * @return void
	 */
	public function track( $event_name, $category, $funnel_step = null, $params = array() ) {
		if ( empty( $event_name ) || ! $this->is_enabled() ) {
			return;
		}

		try {
			$event = array_merge(
				$this->base_params(),
				array(
					'event_id'        => wp_generate_uuid4(),
					'event_name'      => $event_name,
					'event_category'  => $category,
					'event_timestamp' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				),
				$params
			);

			if ( null !== $funnel_step ) {
				$event['funnel_step'] = (int) $funnel_step;
			}

			$this->dispatch( $event );
		} catch ( \Throwable $e ) {
			$this->log_silent( $e );
		}
	}

	/**
	 * Dispatches the event to the collector without blocking the request.
	 *
	 * @param array $event The full event payload (flat key/value pairs).
	 *
	 * @return void
	 */
	protected function dispatch( array $event ) {
		if ( ! defined( 'CLOUDINARY_ENDPOINTS_ANALYTICS' ) ) {
			return;
		}

		wp_remote_post(
			CLOUDINARY_ENDPOINTS_ANALYTICS,
			array(
				'timeout'  => 1,
				'blocking' => false,
				// JSON body so booleans (is_multisite, format_valid, …) stay real
				// booleans on the wire, per spec §2.3 (a form body would coerce
				// them to "1"/"").
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => wp_json_encode( $event ),
			)
		);
	}

	/**
	 * Builds the global parameter envelope attached to every event.
	 *
	 * Mandatory params are always present; contextual params (cloud_name, plan)
	 * are added once a Cloudinary account is connected.
	 *
	 * @return array
	 */
	protected function base_params() {
		$params = array(
			'source'         => self::SOURCE,
			'plugin_version' => $this->plugin->version,
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_VERSION,
			'site_id'        => hash( 'sha256', home_url() ),
			'install_id'     => $this->get_install_id(),
			'session_id'     => $this->get_session_id(),
			'user_role'      => $this->get_user_role(),
			'is_multisite'   => is_multisite(),
		);

		$connect = $this->plugin->get_component( 'connect' );
		if ( $connect && $connect->is_connected() ) {
			$cloud_name = $connect->get_cloud_name();
			if ( ! empty( $cloud_name ) ) {
				$params['cloud_name'] = $cloud_name;
			}

			$plan = $connect->get_usage_stat( 'plan' );
			if ( ! empty( $plan ) ) {
				$params['plan'] = $plan;
			}
		}

		return $params;
	}

	/**
	 * Stable, session-independent installation identifier.
	 *
	 * Generated once and persisted, so events emitted off-interactive
	 * (cron/queue/front-end), where `session_id` is empty, still carry a
	 * durable join key. Unlike `site_id` it survives a domain change.
	 *
	 * @return string
	 */
	protected function get_install_id() {
		$id = get_option( '_cloudinary_install_id' );
		if ( empty( $id ) ) {
			$id = wp_generate_uuid4();
			add_option( '_cloudinary_install_id', $id, '', false );
		}

		return (string) $id;
	}

	/**
	 * Per-admin-session identifier, derived from the hashed WP login token.
	 *
	 * Returns an empty string in non-interactive (cron/async) contexts.
	 *
	 * @return string
	 */
	protected function get_session_id() {
		if ( null !== $this->session_id ) {
			return $this->session_id;
		}

		$this->session_id = '';
		if ( function_exists( 'wp_get_session_token' ) ) {
			$token = wp_get_session_token();
			if ( ! empty( $token ) ) {
				$this->session_id = hash( 'sha256', $token );
			}
		}

		return $this->session_id;
	}

	/**
	 * The primary WordPress role of the acting user.
	 *
	 * @return string
	 */
	protected function get_user_role() {
		$user = wp_get_current_user();
		if ( ! empty( $user->roles ) ) {
			return (string) reset( $user->roles );
		}

		// No acting user (cron/queue/front-end): record the context instead of
		// an empty string so off-interactive events remain distinguishable.
		if ( wp_doing_cron() ) {
			return 'cron';
		}

		return is_admin() ? 'system' : 'front';
	}

	/**
	 * Registers the client-side event bridge endpoint.
	 *
	 * @param array $endpoints The registered endpoints.
	 *
	 * @return array
	 */
	public function rest_endpoints( $endpoints ) {
		$endpoints[ self::$rest_route ] = array(
			'method'              => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'rest_track' ),
			'args'                => array(),
			'permission_callback' => function () {
				return Utils::user_can( 'analytics', 'manage_options' );
			},
		);

		return $endpoints;
	}

	/**
	 * Handles a client-side event, enriching it with the server-side envelope.
	 *
	 * @param WP_REST_Request $request The REST request.
	 *
	 * @return WP_REST_Response
	 */
	public function rest_track( WP_REST_Request $request ) {
		$event_name = sanitize_key( $request->get_param( 'event_name' ) );
		$category   = sanitize_key( $request->get_param( 'event_category' ) );
		$funnel     = $request->get_param( 'funnel_step' );
		$params     = $request->get_param( 'params' );

		$clean = array();
		if ( is_array( $params ) ) {
			foreach ( $params as $key => $value ) {
				$key = sanitize_key( $key );
				// Preserve booleans and numbers (spec §2.3); sanitize strings only.
				if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
					$clean[ $key ] = $value;
				} elseif ( is_string( $value ) ) {
					$clean[ $key ] = sanitize_text_field( $value );
				}
			}
		}

		if ( ! empty( $event_name ) ) {
			$this->track(
				$event_name,
				$category,
				is_numeric( $funnel ) ? (int) $funnel : null,
				$clean
			);
		}

		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * Exposes the analytics config to the client-side bridge via cldData.
	 *
	 * @return void
	 */
	public function enqueue_script_data() {
		$this->plugin->add_script_data(
			'analytics',
			array(
				'endpoint' => Utils::rest_url( REST_API::BASE . '/' . self::$rest_route ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'enabled'  => $this->is_enabled(),
			)
		);
	}

	/**
	 * Emits a one-off smoke-test event when explicitly enabled.
	 *
	 * Used during the POC to validate the collector path end-to-end. Off by
	 * default and throttled so it never floods the collector.
	 *
	 * @return void
	 */
	public function maybe_send_smoke_event() {
		/**
		 * Filter whether the analytics smoke-test event is emitted.
		 *
		 * @hook  cloudinary_analytics_smoke_test
		 * @since 3.3.5
		 *
		 * @param bool $enabled Whether to emit the smoke-test event.
		 *
		 * @return bool
		 */
		if ( ! apply_filters( 'cloudinary_analytics_smoke_test', false ) ) {
			return;
		}

		$throttle_key = '_cloudinary_analytics_smoke';
		if ( get_transient( $throttle_key ) ) {
			return;
		}
		set_transient( $throttle_key, true, 5 * MINUTE_IN_SECONDS );

		$this->track( 'poc_smoke_test', 'system' );
	}

	/**
	 * Logs an error silently (only when debugging) without surfacing it.
	 *
	 * @param \Throwable $error The caught error.
	 *
	 * @return void
	 */
	protected function log_silent( $error ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'Cloudinary analytics: ' . $error->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
