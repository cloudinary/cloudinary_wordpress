<?php
/**
 * Tests for the activation type reported by the `plugin_activated` event.
 *
 * @package Cloudinary
 */

use Cloudinary\Analytics;
use Cloudinary\Connect;
use Cloudinary\Deactivation;
use Cloudinary\Sync;
use Cloudinary\Utils;
use function Cloudinary\get_plugin_instance;

/**
 * Covers Analytics::stash_activation() and the "ever connected" marker.
 */
class Test_Analytics_Activation_Type extends WP_UnitTestCase {

	/**
	 * The analytics component.
	 *
	 * @var Analytics
	 */
	protected $analytics;

	/**
	 * Analytics events sent during the test.
	 *
	 * @var array[]
	 */
	protected $sent = array();

	/**
	 * Option values before the test, keyed by option name.
	 *
	 * @var array
	 */
	protected $original_options = array();

	/**
	 * The plugin's `connected` param before the test.
	 *
	 * @var mixed
	 */
	protected $original_connected;

	/**
	 * The plugin version before the test.
	 *
	 * @var string
	 */
	protected $original_version;

	/**
	 * The plugin version the tests run as. A development checkout reports
	 * its version as a placeholder, which can't be compared.
	 */
	const VERSION = '3.4.0';

	/**
	 * Starts every test from a site that never connected, and captures
	 * outgoing analytics events.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$plugin                   = get_plugin_instance();
		$this->analytics          = $plugin->get_component( 'analytics' );
		$this->original_connected = $plugin->settings->get_param( 'connected', null );
		$this->original_version   = $plugin->version;
		$plugin->version          = self::VERSION;

		foreach ( $this->option_names() as $name ) {
			$this->original_options[ $name ] = get_option( $name );
			delete_option( $name );
		}
		delete_transient( Analytics::PENDING_ACTIVATION );

		$this->sent = array();
		add_filter( 'pre_http_request', array( $this, 'capture_event' ), 1, 3 );
	}

	/**
	 * Restores the options and connection state.
	 *
	 * @return void
	 */
	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'capture_event' ), 1 );
		delete_transient( Analytics::PENDING_ACTIVATION );

		foreach ( $this->original_options as $name => $value ) {
			if ( false === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
		$plugin = get_plugin_instance();
		$plugin->settings->set_param( 'connected', $this->original_connected );
		$plugin->version = $this->original_version;

		parent::tear_down();
	}

	/**
	 * The options the tests change.
	 *
	 * @return string[]
	 */
	protected function option_names() {
		return array(
			Sync::META_KEYS['db_version'],
			Connect::META_KEYS['signature'],
			Analytics::EVER_CONNECTED,
			Analytics::INSTALLED_VERSION,
			Analytics::LAST_ACTIVE,
			Analytics::FEATURE_SNAPSHOT_FLAG,
			Analytics::FIRST_API_FLAG,
		);
	}

	/**
	 * Captures analytics events instead of sending them.
	 *
	 * @param false|array $preempt Whether to preempt the request.
	 * @param array       $args    The request arguments.
	 * @param string      $url     The request URL.
	 *
	 * @return false|array
	 */
	public function capture_event( $preempt, $args, $url ) {
		if ( CLOUDINARY_ENDPOINTS_ANALYTICS !== $url ) {
			return $preempt;
		}
		$this->sent[] = json_decode( $args['body'], true );

		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Runs the activation hook's analytics step and returns what it stashed.
	 *
	 * @return array
	 */
	protected function activate() {
		Analytics::stash_activation();

		return get_transient( Analytics::PENDING_ACTIVATION );
	}

	/**
	 * Without an install marker, it is a fresh install.
	 *
	 * @return void
	 */
	public function test_no_install_marker_is_a_fresh_install() {
		$pending = $this->activate();

		$this->assertSame( 'fresh_install', $pending['activation_type'] );
		$this->assertNull( $pending['previous_version'] );
		$this->assertFalse( $pending['ever_connected'] );
		$this->assertSame( '', get_option( Analytics::FEATURE_SNAPSHOT_FLAG ) );
	}

	/**
	 * A site that kept its install marker but never connected, such as one
	 * reinstalled after deleting the plugin, is a fresh install.
	 *
	 * @return void
	 */
	public function test_same_version_never_connected_is_a_fresh_install() {
		update_option( Sync::META_KEYS['db_version'], self::VERSION );
		update_option( Analytics::LAST_ACTIVE, time() - 3 * DAY_IN_SECONDS );

		$pending = $this->activate();

		$this->assertSame( 'fresh_install', $pending['activation_type'] );
		$this->assertNull( $pending['previous_version'] );
		$this->assertNull( $pending['days_since_last_active'] );
		$this->assertFalse( $pending['ever_connected'] );
		$this->assertSame( '', get_option( Analytics::FEATURE_SNAPSHOT_FLAG ) );
	}

	/**
	 * A site that connected before is a reactivation.
	 *
	 * @return void
	 */
	public function test_same_version_ever_connected_is_a_reactivation() {
		$version = self::VERSION;
		update_option( Sync::META_KEYS['db_version'], $version );
		update_option( Analytics::EVER_CONNECTED, 1 );
		update_option( Analytics::LAST_ACTIVE, time() - 3 * DAY_IN_SECONDS );

		$pending = $this->activate();

		$this->assertSame( 'reactivation', $pending['activation_type'] );
		$this->assertSame( $version, $pending['previous_version'] );
		$this->assertSame( 3, $pending['days_since_last_active'] );
		$this->assertTrue( $pending['ever_connected'] );
		$this->assertFalse( get_option( Analytics::FEATURE_SNAPSHOT_FLAG ) );
	}

	/**
	 * A stored connection signature counts as having connected, for sites
	 * that connected before the marker existed.
	 *
	 * @return void
	 */
	public function test_stored_signature_counts_as_ever_connected() {
		update_option( Sync::META_KEYS['db_version'], self::VERSION );
		update_option( Connect::META_KEYS['signature'], md5( 'cloudinary://key:secret@cloud' ) );

		$pending = $this->activate();

		$this->assertSame( 'reactivation', $pending['activation_type'] );
		$this->assertTrue( $pending['ever_connected'] );
	}

	/**
	 * The cloud name a feature snapshot or first upload was sent for counts
	 * as having connected, since it is kept on disconnect.
	 *
	 * @return void
	 */
	public function test_sent_cloud_name_counts_as_ever_connected() {
		update_option( Sync::META_KEYS['db_version'], self::VERSION );

		update_option( Analytics::FEATURE_SNAPSHOT_FLAG, 'first-cloud' );
		$this->assertSame( 'reactivation', $this->activate()['activation_type'] );

		delete_option( Analytics::FEATURE_SNAPSHOT_FLAG );
		update_option( Analytics::FIRST_API_FLAG, 'first-cloud' );
		$this->assertSame( 'reactivation', $this->activate()['activation_type'] );
	}

	/**
	 * An empty feature snapshot flag only means the site was seen while not
	 * connected.
	 *
	 * @return void
	 */
	public function test_unconnected_snapshot_flag_is_not_a_connection() {
		update_option( Sync::META_KEYS['db_version'], self::VERSION );
		update_option( Analytics::FEATURE_SNAPSHOT_FLAG, '' );

		$this->assertSame( 'fresh_install', $this->activate()['activation_type'] );
	}

	/**
	 * Installing records the installed version, so the next activation of
	 * the same version is a reactivation rather than another upgrade. The
	 * schema version is left to the upgrade steps, none of which runs here.
	 *
	 * @return void
	 */
	public function test_install_records_the_installed_version() {
		update_option( Sync::META_KEYS['db_version'], '3.3.5' );
		update_option( Analytics::EVER_CONNECTED, 1 );

		Utils::install();

		$this->assertSame( 'upgrade', get_transient( Analytics::PENDING_ACTIVATION )['activation_type'] );
		$this->assertSame( self::VERSION, get_option( Analytics::INSTALLED_VERSION ) );
		$this->assertSame( '3.3.5', get_option( Sync::META_KEYS['db_version'] ) );

		Utils::install();

		$this->assertSame( 'reactivation', get_transient( Analytics::PENDING_ACTIVATION )['activation_type'] );
	}

	/**
	 * A downgrade is recorded for analytics without lowering the schema
	 * version, so a later upgrade doesn't run upgrade steps again.
	 *
	 * @return void
	 */
	public function test_install_downgrade_keeps_the_schema_version() {
		update_option( Sync::META_KEYS['db_version'], '3.5.0' );
		update_option( Analytics::INSTALLED_VERSION, '3.5.0' );
		update_option( Analytics::EVER_CONNECTED, 1 );

		Utils::install();

		$pending = get_transient( Analytics::PENDING_ACTIVATION );
		$this->assertSame( 'downgrade', $pending['activation_type'] );
		$this->assertSame( '3.5.0', $pending['previous_version'] );
		$this->assertSame( '3.5.0', get_option( Sync::META_KEYS['db_version'] ) );
		$this->assertSame( self::VERSION, get_option( Analytics::INSTALLED_VERSION ) );

		Utils::install();

		$this->assertSame( 'reactivation', get_transient( Analytics::PENDING_ACTIVATION )['activation_type'] );
	}

	/**
	 * The plugin's uninstall clean-up removes the markers, so a reinstall is
	 * a fresh install.
	 *
	 * Runs in its own process: the clean-up also deletes every setting from
	 * the plugin's in-memory state, which the other tests rely on.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_uninstall_cleanup_removes_the_markers() {
		update_option( Sync::META_KEYS['db_version'], self::VERSION );
		update_option( Analytics::INSTALLED_VERSION, self::VERSION );
		update_option( Analytics::EVER_CONNECTED, 1 );

		$cleanup = new ReflectionMethod( Deactivation::class, 'cleanup_options' );
		$cleanup->setAccessible( true );
		$cleanup->invoke( get_plugin_instance()->get_component( 'deactivation' ) );

		$this->assertFalse( get_option( Sync::META_KEYS['db_version'] ) );
		$this->assertFalse( get_option( Analytics::INSTALLED_VERSION ) );
		$this->assertFalse( get_option( Analytics::EVER_CONNECTED ) );
		$this->assertSame( 'fresh_install', $this->activate()['activation_type'] );
	}

	/**
	 * Upgrades and downgrades still come from the version comparison, whether
	 * or not the site connected.
	 *
	 * @return void
	 */
	public function test_upgrade_and_downgrade_are_unchanged() {
		$older = '3.3.5';
		update_option( Sync::META_KEYS['db_version'], $older );
		$pending = $this->activate();

		$this->assertSame( 'upgrade', $pending['activation_type'] );
		$this->assertSame( $older, $pending['previous_version'] );
		$this->assertFalse( $pending['ever_connected'] );

		// The recorded version takes precedence over db_version.
		$newer = '3.5.0';
		update_option( Analytics::INSTALLED_VERSION, $newer );
		update_option( Analytics::EVER_CONNECTED, 1 );
		$pending = $this->activate();

		$this->assertSame( 'downgrade', $pending['activation_type'] );
		$this->assertSame( $newer, $pending['previous_version'] );
		$this->assertTrue( $pending['ever_connected'] );
	}

	/**
	 * An admin load records the marker once the site is connected, and not
	 * before.
	 *
	 * @return void
	 */
	public function test_admin_load_marks_a_connected_site() {
		$settings = get_plugin_instance()->settings;

		$settings->set_param( 'connected', false );
		$this->analytics->maybe_mark_ever_connected();
		$this->assertFalse( get_option( Analytics::EVER_CONNECTED ) );

		$settings->set_param( 'connected', true );
		$this->analytics->maybe_mark_ever_connected();
		$this->assertEquals( 1, get_option( Analytics::EVER_CONNECTED ) );
	}

	/**
	 * The `plugin_activated` event carries `ever_connected`.
	 *
	 * @return void
	 */
	public function test_event_carries_ever_connected() {
		update_option( Sync::META_KEYS['db_version'], self::VERSION );
		update_option( Analytics::EVER_CONNECTED, 1 );
		$this->activate();

		$this->analytics->maybe_send_pending_activation();

		$events = array_values(
			array_filter(
				$this->sent,
				static function ( $event ) {
					return 'plugin_activated' === $event['event_name'];
				}
			)
		);
		$this->assertCount( 1, $events );
		$this->assertSame( 'reactivation', $events[0]['activation_type'] );
		$this->assertTrue( $events[0]['ever_connected'] );
	}
}
