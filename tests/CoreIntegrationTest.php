<?php
/**
 * Tests what Plugin Hub adds around WordPress itself: ETag revalidation of
 * GitHub API calls, per-release checksums, the guards on updates started from
 * core screens or the background updater, and the Site Health checks.
 *
 * @package PluginHub
 */

namespace {
	if ( ! function_exists( 'download_url' ) ) {
		function download_url( $url ) {
			$GLOBALS['hub_test_downloads'][] = $url;
			return $GLOBALS['hub_test_download_result'] ?? new WP_Error( 'download_failed', 'No download configured.' );
		}
	}
	if ( ! function_exists( 'esc_attr' ) ) {
		function esc_attr( $text ) {
			return htmlspecialchars( (string) $text, ENT_QUOTES );
		}
	}
	if ( ! function_exists( 'esc_url' ) ) {
		function esc_url( $url ) {
			return (string) $url;
		}
	}
	require_once __DIR__ . '/fs-stubs.php';
}

namespace PluginHub {
	require_once __DIR__ . '/wp-api-stubs.php';
	require_once __DIR__ . '/wp-ajax-stubs.php';
	require_once __DIR__ . '/wp-list-table-stub.php';
	require_once dirname( __DIR__ ) . '/includes/class-settings.php';
	require_once dirname( __DIR__ ) . '/includes/class-policy.php';
	require_once dirname( __DIR__ ) . '/includes/class-backups.php';
	require_once dirname( __DIR__ ) . '/includes/class-mu-plugins.php';
	require_once dirname( __DIR__ ) . '/includes/sponsorship.php';
	require_once dirname( __DIR__ ) . '/includes/admin.php';
	require_once dirname( __DIR__ ) . '/includes/class-site-health.php';

	if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
		define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/plugin-hub-plugins-' . getmypid() );
	}
	if ( ! defined( 'WEEK_IN_SECONDS' ) ) {
		define( 'WEEK_IN_SECONDS', 604800 );
	}
	if ( ! function_exists( __NAMESPACE__ . '\\wp_next_scheduled' ) ) {
		function wp_next_scheduled( $hook ) {
			return $GLOBALS['hub_test_next_scheduled'][ $hook ] ?? false;
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\human_time_diff' ) ) {
		function human_time_diff( $from, $to = 0 ) {
			return (int) round( abs( ( $to ? $to : time() ) - $from ) / HOUR_IN_SECONDS ) . ' hours';
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\rest_url' ) ) {
		function rest_url( $path = '' ) {
			return 'https://example.test/wp-json/' . ltrim( $path, '/' );
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\register_rest_route' ) ) {
		function register_rest_route( $route_namespace, $route, $args = array() ) {
			$GLOBALS['hub_test_rest_routes'][ $route_namespace . $route ] = $args;
			return true;
		}
	}
}

namespace PluginHub\Tests {
	use PHPUnit\Framework\TestCase;
	use PluginHub\API;
	use PluginHub\Backups;
	use PluginHub\Site_Health;

	/**
	 * API with a fixed catalog and installed versions read from disk.
	 */
	class Core_Test_API extends API {
		public array $catalog = array();

		public function __construct() {}

		public function get_cached_repos() {
			return $this->catalog;
		}

		public function get_installed_plugin_version( $name ) {
			$file = WP_PLUGIN_DIR . "/$name/$name.php";
			if ( ! is_file( $file ) ) {
				return 'Not Installed';
			}
			preg_match( '/Version:\s*(\S+)/', (string) file_get_contents( $file ), $m );
			return $m[1] ?? 'Not Installed';
		}

		public function log( $message ) {}
	}

	final class CoreIntegrationTest extends TestCase {

		private const API_URL = 'https://api.github.com/repos/Open-WP-Club/demo/releases?per_page=30';
		private const ZIP_URL = 'https://github.com/Open-WP-Club/demo/releases/download/1.0.0/demo.zip';

		private Core_Test_API $api;
		private string $uploads;

		protected function setUp(): void {
			$this->uploads = sys_get_temp_dir() . '/plugin-hub-core-' . getmypid();
			foreach ( array( 'hub_test_options', 'hub_test_transients', 'hub_test_requests', 'hub_test_request_args', 'hub_test_routes', 'hub_test_downloads', 'hub_test_site_transients', 'hub_test_next_scheduled', 'hub_test_rest_routes' ) as $key ) {
				$GLOBALS[ $key ] = array();
			}
			$GLOBALS['hub_test_uploads'] = $this->uploads;
			\hub_test_rmtree( WP_PLUGIN_DIR );
			\hub_test_rmtree( $this->uploads );
			mkdir( WP_PLUGIN_DIR, 0755, true );

			$this->api          = new Core_Test_API();
			$this->api->catalog = array(
				array(
					'name'      => 'demo',
					'version'   => '1.1.0',
					'available' => true,
					'sha256'    => '',
				),
			);
		}

		protected function tearDown(): void {
			\hub_test_rmtree( WP_PLUGIN_DIR );
			\hub_test_rmtree( $this->uploads );
			foreach ( array( 'hub_test_options', 'hub_test_transients', 'hub_test_requests', 'hub_test_request_args', 'hub_test_routes', 'hub_test_downloads', 'hub_test_download_result', 'hub_test_site_transients', 'hub_test_next_scheduled', 'hub_test_rest_routes', 'hub_test_uploads', 'hub_test_github_token', 'hub_test_default_http', 'hub_test_response' ) as $key ) {
				unset( $GLOBALS[ $key ] );
			}
		}

		private function write_plugin( string $name, string $version ): void {
			if ( ! is_dir( WP_PLUGIN_DIR . "/$name" ) ) {
				mkdir( WP_PLUGIN_DIR . "/$name", 0755, true );
			}
			file_put_contents( WP_PLUGIN_DIR . "/$name/$name.php", "<?php\n/*\nPlugin Name: $name\nVersion: $version\n*/\n" );
		}

		private function set_private( string $property, $value ): void {
			$reflection = new \ReflectionProperty( API::class, $property );
			$reflection->setValue( $this->api, $value );
		}

		private function call_private( string $method, ...$args ) {
			$reflection = new \ReflectionMethod( API::class, $method );
			return $reflection->invokeArgs( $this->api, $args );
		}

		private function hub_item( string $package = self::ZIP_URL ): object {
			return (object) array(
				'id'          => 'https://github.com/Open-WP-Club/demo',
				'slug'        => 'demo',
				'plugin'      => 'demo/demo.php',
				'new_version' => '1.0.0',
				'package'     => $package,
			);
		}

		// ------------------------------------------------------------- ETag

		public function test_github_api_answers_are_revalidated_with_their_etag(): void {
			$GLOBALS['hub_test_routes'][ self::API_URL ] = array(
				'status'  => 200,
				'body'    => '[{"tag_name":"1.0.0"}]',
				'headers' => array( 'etag' => 'W/"abc"' ),
			);

			$first = $this->api->github_api_get( self::API_URL );
			$this->assertSame( array( 'code' => 200, 'body' => '[{"tag_name":"1.0.0"}]', 'cached' => false ), $first );
			$this->assertArrayNotHasKey( 'If-None-Match', $GLOBALS['hub_test_request_args'][0]['headers'] );

			// A later request (new API object) sends the ETag and gets a free 304.
			$GLOBALS['hub_test_routes'][ self::API_URL ] = static function ( $url, $args ) {
				return ( $args['headers']['If-None-Match'] ?? '' ) === 'W/"abc"' ? array( 'status' => 304, 'body' => '' ) : array( 'status' => 500, 'body' => '' );
			};
			$this->api = new Core_Test_API();

			$second = $this->api->github_api_get( self::API_URL );
			$this->assertSame( array( 'code' => 200, 'body' => '[{"tag_name":"1.0.0"}]', 'cached' => true ), $second );
		}

		public function test_github_api_answers_are_reused_within_a_request(): void {
			$GLOBALS['hub_test_routes'][ self::API_URL ] = array( 'status' => 200, 'body' => '[]' );

			$this->api->github_api_get( self::API_URL );
			$this->api->github_api_get( self::API_URL );

			$this->assertCount( 1, $GLOBALS['hub_test_requests'] );
		}

		public function test_failed_github_api_answers_are_not_reused_and_404_forgets_the_etag(): void {
			$key                                      = 'plugin_hub_etag_' . md5( self::API_URL . '|anonymous' );
			$GLOBALS['hub_test_transients'][ $key ]   = array( 'etag' => '"old"', 'body' => '[]' );
			$GLOBALS['hub_test_routes'][ self::API_URL ] = array( 'status' => 404, 'body' => '' );

			$this->assertSame( 404, $this->api->github_api_get( self::API_URL )['code'] );
			$this->assertArrayNotHasKey( $key, $GLOBALS['hub_test_transients'], 'A gone resource drops its ETag.' );

			$GLOBALS['hub_test_routes'][ self::API_URL ] = new \WP_Error( 'http_request_failed', 'down' );
			$this->assertInstanceOf( \WP_Error::class, $this->api->github_api_get( self::API_URL ) );
			$this->assertCount( 2, $GLOBALS['hub_test_requests'], 'Failures are asked again.' );
		}

		public function test_etags_are_kept_apart_for_token_and_anonymous_requests_and_large_bodies_are_not_kept(): void {
			$GLOBALS['hub_test_github_token']            = 'ghp_x';
			$GLOBALS['hub_test_routes'][ self::API_URL ] = array(
				'status'  => 200,
				'body'    => '[]',
				'headers' => array( 'etag' => '"t"' ),
			);
			$this->api->github_api_get( self::API_URL );
			$this->assertArrayHasKey( 'plugin_hub_etag_' . md5( self::API_URL . '|token' ), $GLOBALS['hub_test_transients'] );
			$this->assertArrayNotHasKey( 'plugin_hub_etag_' . md5( self::API_URL . '|anonymous' ), $GLOBALS['hub_test_transients'] );

			$big = 'https://api.github.com/repos/Open-WP-Club/mu-plugin/git/trees/main?recursive=1';
			$GLOBALS['hub_test_routes'][ $big ] = array(
				'status'  => 200,
				'body'    => str_repeat( 'x', 600000 ),
				'headers' => array( 'etag' => '"big"' ),
			);
			$this->api->github_api_get( $big );
			$this->assertArrayNotHasKey( 'plugin_hub_etag_' . md5( $big . '|token' ), $GLOBALS['hub_test_transients'] );
		}

		// -------------------------------------------------------- checksums

		public function test_release_checksum_is_read_from_the_sha256_asset_and_cached(): void {
			$sha = str_repeat( 'ab', 32 );
			$GLOBALS['hub_test_routes']['https://github.com/Open-WP-Club/demo/releases/download/1.0.0/demo.zip.sha256'] = array( 'status' => 404, 'body' => '' );
			$GLOBALS['hub_test_routes']['https://github.com/Open-WP-Club/demo/releases/download/v1.0.0/demo.zip.sha256'] = array(
				'status' => 200,
				'body'   => strtoupper( $sha ) . "  demo.zip\n",
			);

			$this->assertSame( $sha, $this->api->get_release_checksum( 'demo', '1.0.0' ) );
			$this->assertSame( $sha, $this->api->get_release_checksum( 'demo', '1.0.0' ) );
			$this->assertCount( 2, $GLOBALS['hub_test_requests'], 'Both tag spellings once, then the cache.' );
		}

		public function test_release_without_checksum_asset_is_remembered_briefly(): void {
			$this->assertSame( '', $this->api->get_release_checksum( 'demo', '1.0.0' ) );
			$this->assertSame( '', $this->api->get_release_checksum( 'demo', '1.0.0' ) );
			$this->assertCount( 2, $GLOBALS['hub_test_requests'] );
			$this->assertSame( '', $this->api->get_release_checksum( '../evil', '1.0.0' ) );
			$this->assertSame( '', $this->api->get_release_checksum( 'demo', '1.0; rm' ) );
			$this->assertCount( 2, $GLOBALS['hub_test_requests'], 'Invalid names never reach the network.' );
		}

		public function test_older_releases_are_verified_with_their_published_checksum(): void {
			$sha = str_repeat( 'cd', 32 );
			$GLOBALS['hub_test_routes']['https://github.com/Open-WP-Club/demo/releases/download/1.0.0/demo.zip.sha256'] = array( 'status' => 200, 'body' => $sha );

			$this->assertTrue( $this->call_private( 'begin_package_verification', $this->api->catalog[0], '1.0.0', self::ZIP_URL ) );
			$this->assertSame( $sha, ( new \ReflectionProperty( API::class, 'expected_checksum' ) )->getValue( $this->api ) );
		}

		public function test_checksum_files_only_describe_the_conventional_zip_asset(): void {
			$GLOBALS['hub_test_options']['plugin_hub_settings'] = array( 'require_checksum' => true );

			$result = $this->call_private( 'begin_package_verification', $this->api->catalog[0], '1.0.0', 'https://github.com/Open-WP-Club/demo/releases/download/1.0.0/other-name.zip' );

			$this->assertSame( 'plugin_hub_no_checksum', $result->get_error_code() );
			$this->assertSame( array(), $GLOBALS['hub_test_requests'], 'No checksum file is looked up for another asset name.' );
		}

		public function test_a_refused_package_reports_its_own_error_instead_of_an_empty_result(): void {
			$skin = new \stdClass();
			$this->assertTrue( $this->call_private( 'upgrader_outcome', true, $skin ) );
			$this->assertFalse( $this->call_private( 'upgrader_outcome', array(), $skin ), 'Plugin_Upgrader returns an empty result when the download was refused.' );
			$this->assertFalse( $this->call_private( 'upgrader_outcome', null, $skin ) );

			$zip = sys_get_temp_dir() . '/plugin-hub-core-pkg-' . getmypid() . '.zip';
			file_put_contents( $zip, 'tampered' );
			$GLOBALS['hub_test_download_result'] = $zip;
			$this->set_private( 'expected_checksum', str_repeat( '0', 64 ) );
			$this->set_private( 'expected_package_url', self::ZIP_URL );
			$this->api->verify_package_checksum( false, self::ZIP_URL );

			$this->assertSame( 'plugin_hub_checksum_mismatch', $this->call_private( 'upgrader_outcome', array(), $skin )->get_error_code() );

			$this->call_private( 'end_package_verification' );
			$this->assertFalse( $this->call_private( 'upgrader_outcome', array(), $skin ), 'The error does not leak into the next operation.' );
		}

		// ---------------------------------------------- core update guards

		public function test_core_background_updates_leave_catalog_plugins_to_plugin_hub(): void {
			$this->assertFalse( $this->api->filter_core_auto_update( true, $this->hub_item() ) );
			$this->assertFalse( $this->api->filter_core_auto_update( null, (object) array( 'plugin' => 'demo/demo.php', 'id' => 'w.org/plugins/demo' ) ) );
			$this->assertTrue( $this->api->filter_core_auto_update( true, (object) array( 'plugin' => 'akismet/akismet.php', 'id' => 'w.org/plugins/akismet' ) ) );
			$this->assertNull( $this->api->filter_core_auto_update( null, (object) array( 'plugin' => 'hello.php' ) ) );
		}

		public function test_plugins_screen_shows_the_plugin_hub_auto_update_state(): void {
			$this->assertSame( '<core toggle>', $this->api->filter_auto_update_setting_html( '<core toggle>', 'akismet/akismet.php' ) );

			$off = $this->api->filter_auto_update_setting_html( '<core toggle>', 'demo/demo.php' );
			$this->assertStringContainsString( 'Auto-updates off in Plugin Hub', $off );
			$this->assertStringContainsString( 'page=plugin-hub', $off );

			$GLOBALS['hub_test_options']['plugin_hub_autoupdate_plugins'] = array( 'demo' );
			$this->assertStringContainsString( 'Auto-updates on in Plugin Hub', $this->api->filter_auto_update_setting_html( '<core toggle>', 'demo/demo.php' ) );
		}

		public function test_updates_from_core_screens_are_checksum_verified(): void {
			$zip = sys_get_temp_dir() . '/plugin-hub-core-pkg-' . getmypid() . '.zip';
			file_put_contents( $zip, 'package' );
			$GLOBALS['hub_test_download_result']                        = $zip;
			$GLOBALS['hub_test_site_transients']['update_plugins']      = (object) array( 'response' => array( 'demo/demo.php' => $this->hub_item() ) );
			$GLOBALS['hub_test_routes'][ self::ZIP_URL . '.sha256' ]    = array( 'status' => 200, 'body' => hash( 'sha256', 'package' ) );

			$this->assertSame( $zip, $this->api->verify_core_package( false, self::ZIP_URL, null, array( 'plugin' => 'demo/demo.php' ) ) );

			$GLOBALS['hub_test_transients'] = array();
			$GLOBALS['hub_test_routes'][ self::ZIP_URL . '.sha256' ] = array( 'status' => 200, 'body' => str_repeat( '0', 64 ) );
			file_put_contents( $zip, 'package' );
			$refused = $this->api->verify_core_package( false, self::ZIP_URL, null, array( 'plugin' => 'demo/demo.php' ) );
			$this->assertSame( 'plugin_hub_checksum_mismatch', $refused->get_error_code() );
			$this->assertFileDoesNotExist( $zip, 'A package that does not match is deleted.' );
		}

		public function test_core_package_check_ignores_other_packages_and_plugin_hubs_own_runs(): void {
			$GLOBALS['hub_test_site_transients']['update_plugins'] = (object) array(
				'response' => array(
					'demo/demo.php'       => $this->hub_item(),
					'akismet/akismet.php' => (object) array( 'id' => 'w.org/plugins/akismet', 'package' => 'https://downloads.wordpress.org/akismet.zip' ),
				),
			);

			$this->assertFalse( $this->api->verify_core_package( false, 'https://downloads.wordpress.org/akismet.zip', null, array( 'plugin' => 'akismet/akismet.php' ) ) );
			$this->assertFalse( $this->api->verify_core_package( false, 'https://example.test/other.zip', null, array( 'plugin' => 'demo/demo.php' ) ), 'A package that is not the offered one is not ours to check.' );
			$this->assertSame( '/already/downloaded.zip', $this->api->verify_core_package( '/already/downloaded.zip', self::ZIP_URL, null, array( 'plugin' => 'demo/demo.php' ) ) );

			$this->set_private( 'own_operation', true );
			$GLOBALS['hub_test_options']['plugin_hub_settings'] = array( 'require_checksum' => true );
			$this->assertFalse( $this->api->verify_core_package( false, self::ZIP_URL, null, array( 'plugin' => 'demo/demo.php' ) ) );
			$this->assertSame( array(), $GLOBALS['hub_test_downloads'] );

			$this->set_private( 'own_operation', false );
			$refused = $this->api->verify_core_package( false, self::ZIP_URL, null, array( 'plugin' => 'demo/demo.php' ) );
			$this->assertSame( 'plugin_hub_no_checksum', $refused->get_error_code(), 'Required checksums apply to core screens too.' );
		}

		public function test_core_updates_of_catalog_plugins_are_backed_up_first(): void {
			if ( ! class_exists( 'ZipArchive' ) ) {
				$this->markTestSkipped( 'The zip extension is not available.' );
			}
			$this->write_plugin( 'demo', '1.0.0' );
			$this->write_plugin( 'other', '2.0.0' );

			$this->assertTrue( $this->api->backup_before_core_update( true, array( 'plugin' => 'demo/demo.php' ) ) );
			$this->assertTrue( $this->api->backup_before_core_update( true, array( 'plugin' => 'other/other.php' ) ) );

			$backups = Backups::all();
			$this->assertCount( 1, $backups );
			$this->assertSame( array( 'demo', '1.0.0' ), array( $backups[0]['repo'], $backups[0]['version'] ) );

			$this->set_private( 'own_operation', true );
			$this->api->backup_before_core_update( true, array( 'plugin' => 'demo/demo.php' ) );
			$error = new \WP_Error( 'x', 'y' );
			$this->set_private( 'own_operation', false );
			$this->assertSame( $error, $this->api->backup_before_core_update( $error, array( 'plugin' => 'demo/demo.php' ) ) );
			$this->assertCount( 1, Backups::all(), 'Plugin Hub backs up its own updates itself; failed installs are left alone.' );
		}

		public function test_core_updates_of_catalog_plugins_are_logged(): void {
			$this->write_plugin( 'demo', '1.1.0' );

			$this->api->log_core_update( null, array( 'type' => 'plugin', 'action' => 'update', 'plugins' => array( 'demo/demo.php', 'akismet/akismet.php' ) ) );
			$this->api->log_core_update( null, array( 'type' => 'plugin', 'action' => 'install', 'plugin' => 'demo/demo.php' ) );
			$this->api->log_core_update( null, array( 'type' => 'theme', 'action' => 'update', 'themes' => array( 'demo' ) ) );

			$log = $GLOBALS['hub_test_options']['plugin_hub_activity_log'];
			$this->assertCount( 1, $log );
			$this->assertSame( array( 'update', 'demo', '1.1.0' ), array( $log[0]['action'], $log[0]['plugin'], $log[0]['version'] ) );

			$this->set_private( 'own_operation', true );
			$this->api->log_core_update( null, array( 'type' => 'plugin', 'action' => 'update', 'plugin' => 'demo/demo.php' ) );
			$this->assertCount( 1, $GLOBALS['hub_test_options']['plugin_hub_activity_log'] );
		}

		// ----------------------------------------------------- Site Health

		private function health(): Site_Health {
			return new Site_Health( $this->api );
		}

		public function test_site_health_registers_direct_and_async_checks(): void {
			$tests = $this->health()->register_tests( array( 'direct' => array(), 'async' => array() ) );

			$this->assertSame( array( 'plugin_hub_cron', 'plugin_hub_backups', 'plugin_hub_catalog' ), array_keys( $tests['direct'] ) );
			$this->assertSame( array( 'plugin_hub_loopback', 'plugin_hub_github' ), array_keys( $tests['async'] ) );
			$this->assertSame( 'https://example.test/wp-json/plugin-hub/v1/site-health/github', $tests['async']['plugin_hub_github']['test'] );
			$this->assertIsCallable( $tests['async']['plugin_hub_loopback']['async_direct_test'] );

			$this->health()->register_routes();
			$this->assertSame( array( 'plugin-hub/v1/site-health/loopback', 'plugin-hub/v1/site-health/github' ), array_keys( $GLOBALS['hub_test_rest_routes'] ) );
		}

		public function test_site_health_cron(): void {
			$this->assertSame( 'critical', $this->health()->test_cron()['status'] );

			$GLOBALS['hub_test_next_scheduled']['plugin_hub_daily_update_check'] = time() - 5 * HOUR_IN_SECONDS;
			$late = $this->health()->test_cron();
			$this->assertSame( 'recommended', $late['status'] );
			$this->assertStringContainsString( '5 hours', $late['description'] );

			$GLOBALS['hub_test_next_scheduled']['plugin_hub_daily_update_check'] = time() + 600;
			$this->assertSame( 'good', $this->health()->test_cron()['status'] );
		}

		public function test_site_health_backups(): void {
			if ( ! class_exists( 'ZipArchive' ) ) {
				$this->markTestSkipped( 'The zip extension is not available.' );
			}
			mkdir( $this->uploads, 0755, true );
			$this->assertSame( 'good', $this->health()->test_backups()['status'] );

			$GLOBALS['hub_test_options']['plugin_hub_settings'] = array( 'backup_enabled' => false );
			$this->assertSame( 'recommended', $this->health()->test_backups()['status'] );

			$GLOBALS['hub_test_options']['plugin_hub_settings'] = array();
			$GLOBALS['hub_test_uploads']                        = $this->uploads . '/missing/deeper';
			$this->assertSame( 'critical', $this->health()->test_backups()['status'], 'Neither the folder nor its parent exists.' );
		}

		public function test_site_health_loopback(): void {
			$this->assertSame( 'good', $this->health()->test_loopback()['status'] );

			$GLOBALS['hub_test_default_http'] = new \WP_Error( 'http_request_failed', 'cURL error 7' );
			$this->assertSame( 'recommended', $this->health()->test_loopback()['status'], 'Blocked loopbacks mean no automatic rollback.' );
			$this->assertSame( 'unreachable', $this->api->loopback_status() );

			$GLOBALS['hub_test_default_http'] = array( 'status' => 500, 'body' => 'There has been a critical error on this website.' );
			$this->assertSame( 'critical', $this->health()->test_loopback()['status'] );

			$GLOBALS['hub_test_options']['plugin_hub_settings'] = array( 'auto_rollback' => false );
			$off = $this->health()->test_loopback();
			$this->assertSame( array( 'recommended', 'Automatic rollback is turned off' ), array( $off['status'], $off['label'] ) );
		}

		public function test_site_health_github(): void {
			$url = 'https://api.github.com/rate_limit';

			$GLOBALS['hub_test_routes'][ $url ] = array( 'status' => 200, 'body' => '{"resources":{"core":{"limit":60,"remaining":42}}}' );
			$anonymous                          = $this->health()->test_github();
			$this->assertSame( 'good', $anonymous['status'] );
			$this->assertStringContainsString( '42 of 60', $anonymous['description'] );

			$GLOBALS['hub_test_routes'][ $url ] = array( 'status' => 200, 'body' => '{"resources":{"core":{"limit":60,"remaining":3}}}' );
			$this->assertSame( 'recommended', $this->health()->test_github()['status'] );

			$GLOBALS['hub_test_github_token']   = 'ghp_expired';
			$GLOBALS['hub_test_routes'][ $url ] = array( 'status' => 401, 'body' => '{"message":"Bad credentials"}' );
			$this->assertSame( 'GitHub rejects the Plugin Hub token', $this->health()->test_github()['label'] );

			$GLOBALS['hub_test_routes'][ $url ] = array( 'status' => 200, 'body' => '{"resources":{"core":{"limit":5000,"remaining":4990}}}' );
			$this->assertSame( array( 'status' => 'token', 'remaining' => 4990, 'limit' => 5000 ), $this->api->check_github_access() );

			$GLOBALS['hub_test_routes'][ $url ] = new \WP_Error( 'http_request_failed', 'down' );
			$this->assertSame( 'critical', $this->health()->test_github()['status'] );
		}

		/**
		 * Every Site Health result in every state, compared with
		 * tests/fixtures/snapshots/site-health.json (HUB_UPDATE_SNAPSHOTS=1 rewrites it).
		 */
		public function test_site_health_results_match_their_snapshot(): void {
			$results = array();
			$health  = $this->health();
			$github  = 'https://api.github.com/rate_limit';

			$results['cron missing'] = $health->test_cron();
			$GLOBALS['hub_test_next_scheduled']['plugin_hub_daily_update_check'] = time() - 5 * HOUR_IN_SECONDS;
			$results['cron late'] = $health->test_cron();
			$GLOBALS['hub_test_next_scheduled']['plugin_hub_daily_update_check'] = time() + 2 * HOUR_IN_SECONDS;
			$results['cron good'] = $health->test_cron();

			if ( class_exists( 'ZipArchive' ) ) {
				mkdir( $this->uploads, 0755, true );
				$results['backups good'] = $health->test_backups();
				$GLOBALS['hub_test_options']['plugin_hub_settings'] = array( 'backup_enabled' => false );
				$results['backups off'] = $health->test_backups();
				$GLOBALS['hub_test_options']['plugin_hub_settings'] = array();
				$GLOBALS['hub_test_uploads']                        = $this->uploads . '/missing/deeper';
				$results['backups unwritable'] = $health->test_backups();
				$GLOBALS['hub_test_uploads'] = $this->uploads;
			}

			$results['loopback good'] = $health->test_loopback();
			$GLOBALS['hub_test_default_http'] = new \WP_Error( 'http_request_failed', 'cURL error 7' );
			$results['loopback unreachable'] = $health->test_loopback();
			$GLOBALS['hub_test_default_http'] = array( 'status' => 500, 'body' => 'There has been a critical error on this website.' );
			$results['loopback broken'] = $health->test_loopback();
			$GLOBALS['hub_test_options']['plugin_hub_settings'] = array( 'auto_rollback' => false );
			$results['loopback rollback off'] = $health->test_loopback();
			$GLOBALS['hub_test_options']['plugin_hub_settings'] = array();

			$GLOBALS['hub_test_routes'][ $github ] = array( 'status' => 200, 'body' => '{"resources":{"core":{"limit":60,"remaining":42}}}' );
			$results['github anonymous'] = $health->test_github();
			$GLOBALS['hub_test_routes'][ $github ] = array( 'status' => 200, 'body' => '{"resources":{"core":{"limit":60,"remaining":3}}}' );
			$results['github low'] = $health->test_github();
			$GLOBALS['hub_test_github_token']      = 'ghp_x';
			$GLOBALS['hub_test_routes'][ $github ] = array( 'status' => 200, 'body' => '{"resources":{"core":{"limit":5000,"remaining":4990}}}' );
			$results['github token'] = $health->test_github();
			$GLOBALS['hub_test_routes'][ $github ] = array( 'status' => 401, 'body' => '{}' );
			$results['github invalid token'] = $health->test_github();
			$GLOBALS['hub_test_routes'][ $github ] = new \WP_Error( 'http_request_failed', 'down' );
			$results['github unreachable'] = $health->test_github();

			$json = str_replace( array( $this->uploads, WP_PLUGIN_DIR ), array( '{uploads}', '{plugins}' ), (string) json_encode( $results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) . "\n";
			$file = __DIR__ . '/fixtures/snapshots/site-health.json';
			if ( getenv( 'HUB_UPDATE_SNAPSHOTS' ) ) {
				file_put_contents( $file, $json );
			}
			$this->assertSame( file_get_contents( $file ), $json );
		}
	}
}
