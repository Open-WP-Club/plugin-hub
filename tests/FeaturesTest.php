<?php
/**
 * Tests of the 1.9.0 catalog features: compatibility checks, withdrawn and
 * abandoned plugins, build attestations, the file comparison, the bulk job
 * queue and the REST / Abilities API.
 *
 * @package PluginHub
 */

namespace {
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
	if ( ! function_exists( 'wp_register_ability' ) ) {
		function wp_register_ability( $name, $args ) {
			$GLOBALS['hub_test_abilities'][ $name ] = $args;
			return null;
		}
	}
	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		function wp_register_ability_category( $slug, $args ) {
			$GLOBALS['hub_test_ability_categories'][ $slug ] = $args;
			return null;
		}
	}
	if ( ! function_exists( 'download_url' ) ) {
		function download_url( $url ) {
			$GLOBALS['hub_test_downloads'][] = $url;
			return $GLOBALS['hub_test_download_result'] ?? new WP_Error( 'download_failed', 'No download configured.' );
		}
	}
	require_once __DIR__ . '/fs-stubs.php';
}

namespace PluginHub {
	require_once __DIR__ . '/wp-api-stubs.php';
	require_once __DIR__ . '/wp-ajax-stubs.php';
	require_once __DIR__ . '/wp-list-table-stub.php';
	require_once dirname( __DIR__ ) . '/includes/class-mu-plugins.php';
	require_once dirname( __DIR__ ) . '/includes/sponsorship.php';
	require_once dirname( __DIR__ ) . '/includes/admin.php';
	require_once dirname( __DIR__ ) . '/includes/class-settings.php';
	require_once dirname( __DIR__ ) . '/includes/class-policy.php';
	require_once dirname( __DIR__ ) . '/includes/class-backups.php';
	require_once dirname( __DIR__ ) . '/includes/class-attestation.php';
	require_once dirname( __DIR__ ) . '/includes/class-job-queue.php';
	require_once dirname( __DIR__ ) . '/includes/class-rest.php';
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
	if ( ! function_exists( __NAMESPACE__ . '\\wp_schedule_single_event' ) ) {
		function wp_schedule_single_event( $timestamp, $hook ) {
			$GLOBALS['hub_test_next_scheduled'][ $hook ] = $timestamp;
			return true;
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\wp_clear_scheduled_hook' ) ) {
		function wp_clear_scheduled_hook( $hook ) {
			unset( $GLOBALS['hub_test_next_scheduled'][ $hook ] );
			return 1;
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\wp_rand' ) ) {
		function wp_rand() {
			return mt_rand();
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\get_current_user_id' ) ) {
		function get_current_user_id() {
			return $GLOBALS['hub_test_user'] ?? 7;
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\wp_set_current_user' ) ) {
		function wp_set_current_user( $id ) {
			$GLOBALS['hub_test_user']       = (int) $id;
			$GLOBALS['hub_test_user_log'][] = (int) $id;
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\register_rest_route' ) ) {
		function register_rest_route( $route_namespace, $route, $args = array() ) {
			$GLOBALS['hub_test_rest_routes'][ $route_namespace . $route ] = $args;
			return true;
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\rest_ensure_response' ) ) {
		function rest_ensure_response( $value ) {
			return $value;
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\sanitize_key' ) ) {
		function sanitize_key( $key ) {
			return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
		}
	}
}

namespace PluginHub\Tests {
	use PHPUnit\Framework\Attributes\DataProvider;
	use PHPUnit\Framework\TestCase;
	use PluginHub\API;
	use PluginHub\Attestation;
	use PluginHub\Job_Queue;
	use PluginHub\Remote_API;
	use PluginHub\Site_Health;

	/**
	 * API with a fixed catalog, fixed installed plugins and recorded operations.
	 */
	class Features_Test_API extends API {
		public array $catalog   = array();
		public array $installed = array();
		public array $active    = array();
		public array $site      = array(
			'wp'  => '7.0',
			'php' => '8.3.0',
		);
		public array $calls     = array();
		public bool $record     = false;
		public $result          = true;

		public function __construct() {}

		public function get_org_repos() {
			return $this->catalog;
		}

		public function get_cached_repos() {
			return $this->catalog;
		}

		public function is_plugin_installed( $name ) {
			return isset( $this->installed[ $name ] );
		}

		public function get_plugin_file( $name ) {
			return isset( $this->installed[ $name ] ) ? "$name/$name.php" : false;
		}

		public function get_installed_plugin_version( $name ) {
			return $this->installed[ $name ] ?? 'Not Installed';
		}

		public function is_plugin_active( $name ) {
			return in_array( $name, $this->active, true );
		}

		protected function get_site_versions() {
			return $this->site;
		}

		public function install_plugin( $repo_name, $version, $background = false ) {
			if ( ! $this->record ) {
				return parent::install_plugin( $repo_name, $version, $background );
			}
			$this->calls[] = array( 'install', $repo_name, $version, $background, $GLOBALS['hub_test_user'] ?? 7 );
			return $this->result;
		}

		public function update_plugin( $repo_name, $version, $is_rollback = false, $background = false, $log_action = '' ) {
			if ( ! $this->record ) {
				return parent::update_plugin( $repo_name, $version, $is_rollback, $background, $log_action );
			}
			$this->calls[] = array( $is_rollback ? 'rollback' : 'update', $repo_name, $version, $background, $GLOBALS['hub_test_user'] ?? 7 );
			return $this->result;
		}

		public function log( $message ) {}
	}

	final class FeaturesTest extends TestCase {

		private const CLI_DIGEST = '09e70fd99387e52be0194131aafbac111d3404970ccc0a936f77654bba5f691e';

		private Features_Test_API $api;

		protected function setUp(): void {
			foreach ( array( 'hub_test_options', 'hub_test_transients', 'hub_test_requests', 'hub_test_request_args', 'hub_test_routes', 'hub_test_downloads', 'hub_test_next_scheduled', 'hub_test_rest_routes', 'hub_test_abilities', 'hub_test_ability_categories', 'hub_test_user_log' ) as $key ) {
				$GLOBALS[ $key ] = array();
			}
			unset( $GLOBALS['hub_test_caps'], $GLOBALS['hub_test_user'] );
			\hub_test_rmtree( WP_PLUGIN_DIR );
			mkdir( WP_PLUGIN_DIR, 0755, true );

			$this->api          = new Features_Test_API();
			$this->api->catalog = array(
				$this->repo( 'alpha', '1.2.0' ),
			);
		}

		protected function tearDown(): void {
			\hub_test_rmtree( WP_PLUGIN_DIR );
			$_POST = array();
			foreach ( array( 'hub_test_options', 'hub_test_transients', 'hub_test_requests', 'hub_test_request_args', 'hub_test_routes', 'hub_test_downloads', 'hub_test_download_result', 'hub_test_next_scheduled', 'hub_test_rest_routes', 'hub_test_abilities', 'hub_test_ability_categories', 'hub_test_user', 'hub_test_user_log', 'hub_test_caps', 'hub_test_response' ) as $key ) {
				unset( $GLOBALS[ $key ] );
			}
		}

		private function repo( string $name, string $version, array $extra = array() ): array {
			return array_merge(
				array(
					'name'         => $name,
					'display_name' => ucfirst( $name ),
					'description'  => '',
					'version'      => $version,
					'repo_url'     => "https://github.com/Open-WP-Club/$name",
					'available'    => true,
					'requires'     => '',
					'tested'       => '',
					'requires_php' => '',
					'sha256'       => '',
					'yanked'       => array(),
					'abandoned'    => false,
					'replaced_by'  => '',
				),
				$extra
			);
		}

		private function call_private( string $method, ...$args ) {
			$reflection = new \ReflectionMethod( API::class, $method );
			return $reflection->invoke( $this->api, ...$args );
		}

		private function halt( callable $callback ): \Hub_Test_Halt {
			try {
				$callback();
			} catch ( \Hub_Test_Halt $halt ) {
				return $halt;
			}
			$this->fail( 'The handler did not answer.' );
		}

		// ------------------------------------------------------ catalog fields

		public function test_catalog_reads_withdrawn_releases_and_maintenance_status(): void {
			$repos = $this->call_private(
				'parse_catalog_content',
				array(
					'products' => array(
						array(
							'type'        => 'plugin',
							'repo_name'   => 'alpha',
							'version'     => '1.2.0',
							'repo_url'    => 'https://github.com/Open-WP-Club/alpha',
							'yanked'      => array( '1.1.0', 'v1.0.0', 'not a version', array( 'x' ) ),
							'abandoned'   => 'Use beta instead.',
							'replaced_by' => 'beta',
						),
						array(
							'type'        => 'plugin',
							'repo_name'   => 'beta',
							'version'     => '2.0.0',
							'repo_url'    => 'https://github.com/Open-WP-Club/beta',
							'yanked'      => array( '1.9.0' => 'Data loss on save.' ),
							'abandoned'   => true,
							'replaced_by' => '../evil',
						),
						array(
							'type'      => 'plugin',
							'repo_name' => 'gamma',
							'version'   => '1.0.0',
							'repo_url'  => 'https://github.com/Open-WP-Club/gamma',
							'yanked'    => 'nonsense',
							'abandoned' => 'no',
						),
					),
				)
			);

			$this->assertSame( array( '1.1.0' => '', '1.0.0' => '' ), $repos[0]['yanked'], 'Lists are accepted, a "v" prefix is dropped and invalid entries are skipped.' );
			$this->assertSame( 'Use beta instead.', $repos[0]['abandoned'] );
			$this->assertSame( 'beta', $repos[0]['replaced_by'] );

			$this->assertSame( array( '1.9.0' => 'Data loss on save.' ), $repos[1]['yanked'], 'Objects map a version to its reason.' );
			$this->assertSame( '', $repos[1]['abandoned'], 'true means abandoned without an explanation.' );
			$this->assertSame( '', $repos[1]['replaced_by'], 'An invalid replacement is dropped.' );

			$this->assertSame( array(), $repos[2]['yanked'] );
			$this->assertSame( 'no', $repos[2]['abandoned'], 'Any non-empty text counts as an explanation.' );
		}

		public function test_withdrawn_reason_matches_versions_loosely(): void {
			$repo = $this->repo( 'alpha', '1.2.0', array( 'yanked' => array( '1.1' => 'Broken.' ) ) );

			$this->assertSame( 'Broken.', $this->api->get_withdrawn_reason( $repo, '1.1.0' ) );
			$this->assertSame( 'Broken.', $this->api->get_withdrawn_reason( $repo, 'v1.1' ) );
			$this->assertNull( $this->api->get_withdrawn_reason( $repo, '1.2.0' ) );
			$this->assertNull( $this->api->get_withdrawn_reason( $this->repo( 'beta', '1.0.0' ), '1.0.0' ) );
		}

		// -------------------------------------------------------- compatibility

		public function test_compatibility_compares_wordpress_and_php(): void {
			$repo = $this->repo( 'alpha', '1.2.0', array( 'requires' => '7.1', 'requires_php' => '8.4' ) );

			$this->assertSame(
				array( 'It requires WordPress 7.1; this site runs 7.0.', 'It requires PHP 8.4; this site runs 8.3.0.' ),
				$this->api->get_compatibility_issues( $repo )
			);

			$this->api->site = array(
				'wp'  => '7.1',
				'php' => '8.4.0',
			);
			$this->assertSame( array(), $this->api->get_compatibility_issues( $repo ), 'Equal versions are compatible.' );
			$this->assertSame( array(), $this->api->get_compatibility_issues( $this->repo( 'beta', '1.0.0' ) ), 'The defaults are met by every site that runs Plugin Hub.' );
		}

		public function test_site_versions_drop_prerelease_suffixes(): void {
			$GLOBALS['hub_test_wp_version'] = '7.1-beta2-12345';
			$api                            = new class() extends API {
				public function __construct() {}
				public function versions() {
					return $this->get_site_versions();
				}
			};
			$versions = $api->versions();
			unset( $GLOBALS['hub_test_wp_version'] );

			$this->assertSame( '7.1', $versions['wp'] );
			$this->assertSame( PHP_VERSION, $versions['php'] );
		}

		public function test_update_block_reasons_in_order(): void {
			$this->api->installed = array( 'alpha' => '1.0.0' );
			$repo                 = $this->repo( 'alpha', '1.2.0' );

			$this->assertSame( '', $this->api->get_update_block_reason( $repo, '1.0.0' ) );
			$this->assertTrue( $this->api->is_update_allowed( $repo, '1.0.0' ) );
			$this->assertSame( '', $this->api->get_update_block_reason( $repo, '1.2.0' ), 'No update, no reason.' );

			$GLOBALS['hub_test_options']['plugin_hub_failed_versions'] = array( 'alpha' => array( '1.2.0' ) );
			$this->assertSame( 'Update to 1.2.0 failed its health check earlier and is not offered again.', $this->api->get_update_block_reason( $repo, '1.0.0' ) );

			$repo['requires_php'] = '9.0';
			$this->assertSame( 'Update to 1.2.0 is not compatible with this site: It requires PHP 9.0; this site runs 8.3.0.', $this->api->get_update_block_reason( $repo, '1.0.0' ) );

			$repo['yanked'] = array( '1.2.0' => '' );
			$this->assertSame( 'Version 1.2.0 was withdrawn from the catalog.', $this->api->get_update_block_reason( $repo, '1.0.0' ) );

			$GLOBALS['hub_test_options']['plugin_hub_pins'] = array( 'alpha' => '1.0.0' );
			$this->assertSame( 'Update to 1.2.0 is blocked by the pin 1.0.0.', $this->api->get_update_block_reason( $repo, '1.0.0' ) );
			$this->assertFalse( $this->api->is_update_allowed( $repo, '1.0.0' ) );
		}

		public function test_install_and_update_refuse_withdrawn_and_incompatible_releases(): void {
			$this->api->catalog = array( $this->repo( 'alpha', '1.2.0', array( 'requires_php' => '9.0' ) ) );

			$result = $this->api->install_plugin( 'alpha', '1.2.0' );
			$this->assertSame( 'plugin_hub_incompatible', $result->get_error_code() );
			$this->assertSame( 'This version is not compatible with this site. It requires PHP 9.0; this site runs 8.3.0.', $result->get_error_message() );

			$this->api->catalog = array( $this->repo( 'alpha', '1.2.0', array( 'yanked' => array( '1.2.0' => 'Security issue.' ) ) ) );
			$result             = $this->api->install_plugin( 'alpha', '1.2.0' );
			$this->assertSame( 'plugin_hub_withdrawn', $result->get_error_code() );
			$this->assertSame( 'Version 1.2.0 was withdrawn from the catalog and cannot be installed. Security issue.', $result->get_error_message() );

			$this->api->installed = array( 'alpha' => '1.1.0' );
			$this->api->catalog   = array( $this->repo( 'alpha', '1.2.0', array( 'yanked' => array( '1.0.0' => '' ), 'requires_php' => '9.0' ) ) );
			$this->assertSame( 'plugin_hub_incompatible', $this->api->update_plugin( 'alpha', '1.2.0' )->get_error_code() );
			$this->assertSame( 'plugin_hub_withdrawn', $this->api->update_plugin( 'alpha', '1.0.0', true )->get_error_code(), 'No rollback to a withdrawn release.' );
			$this->assertNotSame( 'plugin_hub_incompatible', $this->api->update_plugin( 'alpha', '0.9.0', true )->get_error_code(), 'The catalog requirements describe the current release only, so rollbacks are not checked against them.' );
		}

		// ----------------------------------------------------- catalog warnings

		public function test_catalog_warnings_for_installed_plugins(): void {
			$this->api->catalog   = array(
				$this->repo( 'alpha', '1.2.0', array( 'yanked' => array( '1.1.0' => 'Data loss.' ) ) ),
				$this->repo( 'beta', '1.0.0', array( 'yanked' => array( '1.0.0' => '' ) ) ),
				$this->repo( 'gamma', '2.0.0', array( 'abandoned' => 'Merged into alpha.', 'replaced_by' => 'alpha' ) ),
				$this->repo( 'delta', '1.0.0', array( 'abandoned' => '' ) ),
				$this->repo( 'unused', '1.0.0', array( 'yanked' => array( '1.0.0' => '' ), 'abandoned' => '' ) ),
			);
			$this->api->installed = array(
				'alpha' => '1.1.0',
				'beta'  => '1.0.0',
				'gamma' => '2.0.0',
				'delta' => '1.0.0',
			);

			$warnings = $this->api->get_catalog_warnings();

			$this->assertSame(
				array(
					array( 'alpha', 'withdrawn', 'Alpha 1.1.0 was withdrawn by its developers. Data loss. Update to 1.2.0.' ),
					array( 'beta', 'withdrawn', 'Beta 1.0.0 was withdrawn by its developers. Roll back to an earlier version or deactivate the plugin.' ),
					array( 'gamma', 'abandoned', 'Gamma is no longer maintained. Merged into alpha. Its replacement is alpha.' ),
					array( 'delta', 'abandoned', 'Delta is no longer maintained.' ),
				),
				array_map(
					static function ( $warning ) {
						return array( $warning['repo'], $warning['type'], $warning['message'] );
					},
					$warnings
				),
				'Plugins that are not installed are not reported.'
			);
		}

		public function test_site_health_reports_catalog_warnings(): void {
			$health = new Site_Health( $this->api );

			$this->assertSame( 'good', $health->test_catalog()['status'] );

			$this->api->catalog   = array( $this->repo( 'alpha', '1.2.0', array( 'abandoned' => '' ) ) );
			$this->api->installed = array( 'alpha' => '1.2.0' );
			$result               = $health->test_catalog();
			$this->assertSame( 'recommended', $result['status'] );
			$this->assertSame( 'An installed plugin is no longer maintained', $result['label'] );
			$this->assertStringContainsString( '<li>Alpha is no longer maintained.</li>', $result['description'] );

			$this->api->catalog = array( $this->repo( 'alpha', '1.2.0', array( 'abandoned' => '', 'yanked' => array( '1.2.0' => '<b>x</b>' ) ) ) );
			$result             = $health->test_catalog();
			$this->assertSame( 'critical', $result['status'], 'A withdrawn release outweighs an abandoned plugin.' );
			$this->assertSame( 'A withdrawn plugin release is installed', $result['label'] );
			$this->assertStringNotContainsString( '<b>', $result['description'], 'Catalog text is escaped.' );
		}

		// --------------------------------------------------------- attestation

		private function fixture( string $name ): string {
			return (string) file_get_contents( __DIR__ . '/fixtures/attestation/' . $name );
		}

		private function cli_bundle(): array {
			return json_decode( $this->fixture( 'cli-provenance.json' ), true );
		}

		public function test_snappy_decoding_of_stored_bundles(): void {
			$this->assertSame( $this->fixture( 'cli-provenance.json' ), Attestation::snappy_decode( $this->fixture( 'cli-provenance.json.sn' ) ) );

			// Literal "abcd" followed by a copy of 8 bytes at offset 4 (overlapping).
			$this->assertSame( 'abcdabcdabcd', Attestation::snappy_decode( "\x0c" . "\x0c" . 'abcd' . "\x11\x04" ) );
			$this->assertFalse( Attestation::snappy_decode( '' ) );
			$this->assertFalse( Attestation::snappy_decode( "\x05\x0cab" ), 'A literal longer than the input is refused.' );
			$this->assertFalse( Attestation::snappy_decode( "\x08\x11\x04" ), 'A copy before any output is refused.' );
			$this->assertFalse( Attestation::snappy_decode( "\x09\x0c" . 'abcd' ), 'The declared length must match.' );
			$this->assertFalse( Attestation::snappy_decode( "\xff\xff\xff\xff\x7f" ), 'Oversized output is refused.' );
		}

		public function test_trust_roots_come_from_the_bundled_sigstore_root(): void {
			$roots = Attestation::trust_roots();

			$this->assertCount( 2, $roots['fulcio'] );
			$this->assertSame( array( 'c0d23d6ad406973f9559f3ba2d1ca01f84147d8ffc5b8445c224f98b9591801d' ), array_keys( $roots['rekor'] ), 'Only the ECDSA (Rekor v1) log is used.' );
			$this->assertStringStartsWith( '-----BEGIN CERTIFICATE-----', $roots['fulcio'][1][0] );
			$this->assertStringStartsWith( '-----BEGIN PUBLIC KEY-----', reset( $roots['rekor'] ) );
		}

		public function test_a_real_github_provenance_bundle_verifies(): void {
			$this->assertTrue( Attestation::verify_bundle( $this->cli_bundle(), self::CLI_DIGEST, 'https://github.com/cli/cli' ) );
			$this->assertTrue( Attestation::verify_bundle( $this->cli_bundle(), strtoupper( self::CLI_DIGEST ), 'https://github.com/CLI/cli/' ), 'Digest and repository compare case-insensitively.' );
		}

		/**
		 * @return array<string, array{0: callable, 1: string, 2?: string}>
		 */
		public static function tampered_bundles(): array {
			return array(
				'other repository'     => array( static fn( $b ) => $b, 'The package was built from https://github.com/cli/cli, not https://github.com/Open-WP-Club/alpha.', 'https://github.com/Open-WP-Club/alpha' ),
				'other package'        => array( static fn( $b ) => $b, 'The attestation does not cover this package.', '', str_repeat( 'a', 64 ) ),
				'not a bundle'         => array( static fn( $b ) => array_merge( $b, array( 'mediaType' => 'application/json' ) ), 'The attestation is not a Sigstore bundle.' ),
				'no envelope'          => array( static fn( $b ) => array_diff_key( $b, array( 'dsseEnvelope' => 1 ) ), 'The attestation has no signed in-toto statement.' ),
				'wrong payload type'   => array(
					static function ( $b ) {
						$b['dsseEnvelope']['payloadType'] = 'text/plain';
						return $b;
					},
					'The attestation has no signed in-toto statement.',
				),
				'other predicate'      => array(
					static function ( $b ) {
						$statement                    = json_decode( base64_decode( $b['dsseEnvelope']['payload'] ), true );
						$statement['predicateType']   = 'https://example.org/other';
						$b['dsseEnvelope']['payload'] = base64_encode( json_encode( $statement ) );
						return $b;
					},
					'The attestation is not SLSA build provenance.',
				),
				'payload swapped'      => array(
					static function ( $b ) {
						$statement                    = json_decode( base64_decode( $b['dsseEnvelope']['payload'] ), true );
						$statement['predicate']       = array();
						$b['dsseEnvelope']['payload'] = base64_encode( json_encode( $statement ) );
						return $b;
					},
					'The attestation signature is invalid.',
				),
				'forged signature'     => array(
					static function ( $b ) {
						$b['dsseEnvelope']['signatures'][0]['sig'] = base64_encode( str_repeat( 'x', 70 ) );
						return $b;
					},
					'The attestation signature is invalid.',
				),
				'no certificate'       => array(
					static function ( $b ) {
						unset( $b['verificationMaterial']['certificate'] );
						return $b;
					},
					'The attestation has no readable signing certificate.',
				),
				'self-made certificate' => array(
					static function ( $b ) {
						$key  = openssl_pkey_new( array( 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1' ) );
						$csr  = openssl_csr_new( array( 'commonName' => 'sigstore' ), $key );
						$cert = openssl_csr_sign( $csr, null, $key, 1 );
						openssl_x509_export( $cert, $pem );
						$b['verificationMaterial']['certificate']['rawBytes'] = trim( preg_replace( '/-----[^-]+-----|\s/', '', $pem ) );
						return $b;
					},
					'The signing certificate was not issued by Sigstore.',
				),
				'no log entry'         => array(
					static function ( $b ) {
						unset( $b['verificationMaterial']['tlogEntries'] );
						return $b;
					},
					'The attestation has no signed transparency log timestamp that Plugin Hub can check.',
				),
				'unknown log'          => array(
					static function ( $b ) {
						$b['verificationMaterial']['tlogEntries'][0]['logId']['keyId'] = base64_encode( str_repeat( 'k', 32 ) );
						return $b;
					},
					'The attestation was logged in an unknown transparency log.',
				),
				'moved timestamp'      => array(
					static function ( $b ) {
						$b['verificationMaterial']['tlogEntries'][0]['integratedTime'] = (string) ( (int) $b['verificationMaterial']['tlogEntries'][0]['integratedTime'] + 3600 );
						return $b;
					},
					'The transparency log timestamp is invalid.',
				),
			);
		}

		#[DataProvider( 'tampered_bundles' )]
		public function test_tampered_bundles_are_refused( callable $tamper, string $message, string $repository = '', string $digest = '' ): void {
			$result = Attestation::verify_bundle( $tamper( $this->cli_bundle() ), '' !== $digest ? $digest : self::CLI_DIGEST, '' !== $repository ? $repository : 'https://github.com/cli/cli' );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'plugin_hub_attestation_invalid', $result->get_error_code() );
			$this->assertSame( $message, $result->get_error_message() );
		}

		public function test_a_log_entry_of_another_envelope_is_refused(): void {
			$bundle = $this->cli_bundle();
			$trust  = Attestation::trust_roots();
			// A signed log entry is bound to its envelope through the payload hash.
			$this->assertTrue( Attestation::verify_bundle( $bundle, self::CLI_DIGEST, 'https://github.com/cli/cli', $trust ) );

			$trust['fulcio'] = array();
			$this->assertSame( 'The signing certificate was not issued by Sigstore.', Attestation::verify_bundle( $bundle, self::CLI_DIGEST, 'https://github.com/cli/cli', $trust )->get_error_message(), 'Explicit trust roots replace the bundled ones.' );
		}

		public function test_der_strings(): void {
			$this->assertSame( 'https://x', Attestation::der_string( "\x0c\x09https://x" ) );
			$this->assertSame( str_repeat( 'a', 200 ), Attestation::der_string( "\x0c\x81\xc8" . str_repeat( 'a', 200 ) ) );
			$this->assertSame( 'plain', Attestation::der_string( 'plain' ), 'Older extensions hold the raw string.' );
		}

		private function attestation_route( string $repo, string $digest ): string {
			return "https://api.github.com/repos/Open-WP-Club/$repo/attestations/sha256:$digest?predicate_type=provenance&per_page=10";
		}

		public function test_verify_attestation_fetches_stored_bundles(): void {
			$this->api->catalog = array( $this->repo( 'cli', '1.0.0' ) );
			$bundle_url         = 'https://tmaproduction.blob.core.windows.net/attestations/1.json.sn';
			$GLOBALS['hub_test_routes'][ $this->attestation_route( 'cli', self::CLI_DIGEST ) ] = array(
				'status' => 200,
				'body'   => json_encode( array( 'attestations' => array( array( 'bundle' => null, 'bundle_url' => $bundle_url ) ) ) ),
			);
			$GLOBALS['hub_test_routes'][ $bundle_url ] = array(
				'status' => 200,
				'body'   => $this->fixture( 'cli-provenance.json.sn' ),
			);

			$result = $this->api->verify_attestation( 'cli', self::CLI_DIGEST );

			$this->assertInstanceOf( \WP_Error::class, $result, 'The fixture was built from cli/cli, not Open-WP-Club/cli.' );
			$this->assertSame( 'The package was built from https://github.com/cli/cli, not https://github.com/Open-WP-Club/cli.', $result->get_error_message() );
			$this->assertContains( $bundle_url, $GLOBALS['hub_test_requests'], 'Snappy-compressed bundles are downloaded and decoded.' );
		}

		public function test_verify_attestation_failures_and_cache(): void {
			$digest = str_repeat( 'b', 64 );

			$this->assertSame( 'plugin_hub_invalid', $this->api->verify_attestation( '../x', $digest )->get_error_code() );
			$this->assertSame( 'plugin_hub_invalid', $this->api->verify_attestation( 'alpha', 'nothex' )->get_error_code() );

			$GLOBALS['hub_test_routes'][ $this->attestation_route( 'alpha', $digest ) ] = array(
				'status' => 404,
				'body'   => '',
			);
			$this->assertSame( 'No build attestation was published for this package.', $this->api->verify_attestation( 'alpha', $digest )->get_error_message() );

			$GLOBALS['hub_test_routes'][ $this->attestation_route( 'alpha', $digest ) ] = array(
				'status' => 500,
				'body'   => '',
			);
			$this->assertSame( 'plugin_hub_attestation_unavailable', $this->api->verify_attestation( 'alpha', $digest )->get_error_code() );

			$GLOBALS['hub_test_routes'][ $this->attestation_route( 'alpha', $digest ) ] = array(
				'status' => 200,
				'body'   => json_encode( array( 'attestations' => array( array( 'bundle_url' => 'http://insecure.test/b' ), array( 'bundle' => array( 'mediaType' => 'x' ) ) ) ) ),
			);
			$this->assertSame( 'The attestation is not a Sigstore bundle.', $this->api->verify_attestation( 'alpha', $digest )->get_error_message(), 'Plain HTTP bundle URLs are skipped.' );
			$this->assertNotContains( 'http://insecure.test/b', $GLOBALS['hub_test_requests'] );

			$GLOBALS['hub_test_transients'][ 'plugin_hub_att_' . md5( 'alpha:' . $digest ) ] = 'ok';
			$this->assertTrue( $this->api->verify_attestation( 'alpha', $digest ), 'A verified package is remembered.' );
		}

		public function test_required_attestation_guards_downloads(): void {
			$file = tempnam( sys_get_temp_dir(), 'hub' );
			file_put_contents( $file, 'package' );
			$digest                              = hash( 'sha256', 'package' );
			$GLOBALS['hub_test_download_result'] = $file;

			$this->assertSame( $file, $this->call_private( 'download_and_verify', 'https://github.com/x.zip', $digest, 'alpha' ), 'Not required: no attestation lookup.' );
			$this->assertSame( array(), $GLOBALS['hub_test_requests'] );

			$GLOBALS['hub_test_options']['plugin_hub_settings'] = array( 'require_attestation' => true );
			$GLOBALS['hub_test_routes'][ $this->attestation_route( 'alpha', $digest ) ] = array(
				'status' => 404,
				'body'   => '',
			);
			$result = $this->call_private( 'download_and_verify', 'https://github.com/x.zip', '', 'alpha' );
			$this->assertSame( 'plugin_hub_no_attestation', $result->get_error_code() );
			$this->assertSame( 'The package has no valid build attestation, which the Plugin Hub settings require. No build attestation was published for this package.', $result->get_error_message() );
			$this->assertFileDoesNotExist( $file, 'A refused package is deleted.' );

			file_put_contents( $file, 'package' );
			$GLOBALS['hub_test_transients'][ 'plugin_hub_att_' . md5( 'alpha:' . $digest ) ] = 'ok';
			$this->assertSame( $file, $this->call_private( 'download_and_verify', 'https://github.com/x.zip', '', 'alpha' ) );
			$this->assertSame( $file, $this->call_private( 'download_and_verify', 'https://github.com/x.zip', '', '' ), 'Without a repository (file comparison) nothing is checked.' );
			@unlink( $file );
		}

		public function test_required_attestation_arms_verification_without_a_checksum(): void {
			$repo = $this->repo( 'alpha', '1.2.0' );
			$url  = 'https://github.com/Open-WP-Club/alpha/releases/download/v1.2.0/other.zip';

			$this->assertTrue( $this->call_private( 'begin_package_verification', $repo, '1.2.0', $url ) );
			$this->assertSame( '', ( new \ReflectionProperty( API::class, 'expected_package_url' ) )->getValue( $this->api ), 'No checksum and no attestation: nothing to check.' );

			$GLOBALS['hub_test_options']['plugin_hub_settings'] = array( 'require_attestation' => true );
			$this->assertTrue( $this->call_private( 'begin_package_verification', $repo, '1.2.0', $url ) );
			$this->assertSame( $url, ( new \ReflectionProperty( API::class, 'expected_package_url' ) )->getValue( $this->api ) );
			$this->assertSame( 'alpha', ( new \ReflectionProperty( API::class, 'expected_package_repo' ) )->getValue( $this->api ) );

			$this->call_private( 'end_package_verification' );
			$this->assertSame( '', ( new \ReflectionProperty( API::class, 'expected_package_repo' ) )->getValue( $this->api ) );

			$GLOBALS['hub_test_options']['plugin_hub_settings'] = array(
				'require_attestation' => true,
				'require_checksum'    => true,
			);
			$this->assertSame( 'plugin_hub_no_checksum', $this->call_private( 'begin_package_verification', $repo, '1.2.0', $url )->get_error_code(), 'Required checksums still apply.' );
		}

		// ------------------------------------------------------ file comparison

		private function zip( array $files ): string {
			$path = tempnam( sys_get_temp_dir(), 'hubzip' );
			$zip  = new \ZipArchive();
			$zip->open( $path, \ZipArchive::OVERWRITE );
			foreach ( $files as $name => $content ) {
				if ( null === $content ) {
					$zip->addEmptyDir( $name );
				} else {
					$zip->addFromString( $name, $content );
				}
			}
			$zip->close();
			return $path;
		}

		private function install_files( string $name, array $files ): void {
			foreach ( $files as $path => $content ) {
				$full = WP_PLUGIN_DIR . "/$name/$path";
				if ( ! is_dir( dirname( $full ) ) ) {
					mkdir( dirname( $full ), 0755, true );
				}
				file_put_contents( $full, $content );
			}
			$this->api->installed[ $name ] = '1.0.0';
		}

		public function test_release_diff_lists_added_changed_and_removed_files(): void {
			$this->install_files(
				'alpha',
				array(
					'alpha.php'        => 'main v1',
					'readme.txt'       => 'same',
					'includes/old.php' => 'gone',
					'assets/a.css'     => 'body{}',
				)
			);
			$GLOBALS['hub_test_download_result'] = $this->zip(
				array(
					'alpha/'             => null,
					'alpha/alpha.php'    => 'main v2 longer',
					'alpha/readme.txt'   => 'same',
					'alpha/assets/a.css' => 'body{}',
					'alpha/includes/new.php' => 'new',
					'__MACOSX/alpha/._alpha.php' => 'junk',
				)
			);
			$this->stub_release( 'alpha', '1.2.0' );

			$diff = $this->api->get_release_diff( 'alpha', 'v1.2.0' );

			$this->assertSame( '1.0.0', $diff['from'] );
			$this->assertSame( '1.2.0', $diff['to'] );
			$this->assertFalse( $diff['verified'] );
			$this->assertSame( array( 'includes/new.php' ), $diff['added'] );
			$this->assertSame( array( 'includes/old.php' ), $diff['removed'] );
			$this->assertSame(
				array(
					array(
						'path'     => 'alpha.php',
						'old_size' => 7,
						'new_size' => 14,
					),
				),
				$diff['changed']
			);
			$this->assertSame( 2, $diff['unchanged'] );
			$this->assertFileDoesNotExist( $GLOBALS['hub_test_download_result'], 'The download is deleted.' );

			$this->assertSame( $diff, $this->api->get_release_diff( 'alpha', '1.2.0' ), 'The result is cached.' );
			$this->assertCount( 1, $GLOBALS['hub_test_downloads'] );
		}

		private function stub_release( string $repo, string $version ): void {
			$GLOBALS['hub_test_transients'][ 'plugin_hub_release_' . md5( $repo . ':' . $version ) ] = "https://github.com/Open-WP-Club/$repo/releases/download/v$version/$repo.zip";
		}

		public function test_release_diff_verifies_the_package_checksum(): void {
			$this->install_files( 'alpha', array( 'alpha.php' => 'x' ) );
			$GLOBALS['hub_test_download_result']           = $this->zip( array( 'alpha.php' => 'x' ) );
			$this->api->catalog                            = array( $this->repo( 'alpha', '1.2.0', array( 'sha256' => str_repeat( 'c', 64 ) ) ) );
			$this->stub_release( 'alpha', '1.2.0' );

			$result = $this->api->get_release_diff( 'alpha', '1.2.0' );
			$this->assertSame( 'plugin_hub_checksum_mismatch', $result->get_error_code() );

			$GLOBALS['hub_test_download_result'] = $this->zip( array( 'alpha.php' => 'x' ) );
			$this->api->catalog[0]['sha256']     = hash_file( 'sha256', $GLOBALS['hub_test_download_result'] );
			$diff                                = $this->api->get_release_diff( 'alpha', '1.2.0' );
			$this->assertTrue( $diff['verified'] );
			$this->assertSame( 1, $diff['unchanged'], 'Packages without a top folder are compared as they are.' );
		}

		public function test_release_diff_errors(): void {
			$this->assertSame( 'plugin_hub_invalid', $this->api->get_release_diff( '../x', '1.0.0' )->get_error_code() );
			$this->assertSame( 'plugin_hub_invalid', $this->api->get_release_diff( 'alpha', 'latest' )->get_error_code() );
			$this->assertSame( 'plugin_hub_not_found', $this->api->get_release_diff( 'alpha', '1.0.0' )->get_error_code(), 'Not installed.' );
			$this->assertSame( 'plugin_hub_not_found', $this->api->get_release_diff( 'zeta', '1.0.0' )->get_error_code(), 'Not in the catalog.' );

			$this->install_files( 'alpha', array( 'alpha.php' => 'x' ) );
			$this->stub_release( 'alpha', '1.2.0' );
			$path = tempnam( sys_get_temp_dir(), 'hubbad' );
			file_put_contents( $path, 'not a zip' );
			$GLOBALS['hub_test_download_result'] = $path;
			$this->assertSame( 'plugin_hub_bad_package', $this->api->get_release_diff( 'alpha', '1.2.0' )->get_error_code() );
		}

		public function test_release_diff_refuses_very_large_plugins(): void {
			$this->install_files( 'alpha', array( 'a.php' => '1', 'b.php' => '2', 'c.php' => '3' ) );
			( new \ReflectionProperty( API::class, 'maximum_diff_files' ) )->setValue( $this->api, 2 );

			$this->assertSame( 'plugin_hub_diff_too_large', $this->api->get_release_diff( 'alpha', '1.2.0' )->get_error_code() );

			$this->assertSame( 'plugin_hub_diff_too_large', $this->call_private( 'list_package_files', $this->zip( array( 'a' => '1', 'b' => '2', 'c' => '3' ) ) )->get_error_code() );
		}

		public function test_release_diff_ajax(): void {
			$_POST = array(
				'repo'    => 'alpha',
				'version' => '1.0.0',
			);
			$halt  = $this->halt( fn() => $this->api->ajax_get_release_diff() );
			$this->assertSame( 'json_error', $halt->kind );
			$this->assertSame( 'Plugin not found.', $halt->data );

			$GLOBALS['hub_test_caps'] = array( 'install_plugins' );
			$this->assertSame( 'You do not have permission.', $this->halt( fn() => $this->api->ajax_get_release_diff() )->data );
		}

		// ------------------------------------------------------------ job queue

		public function test_queue_add_claim_and_finish(): void {
			$ids = Job_Queue::add(
				array(
					array(
						'op'      => 'install',
						'repo'    => 'alpha',
						'version' => '1.2.0',
					),
					array(
						'op'      => 'update',
						'repo'    => 'beta',
						'version' => '2.0.0',
					),
				),
				5
			);

			$this->assertCount( 2, $ids );
			$this->assertSame( 2, Job_Queue::count() );
			$this->assertGreaterThan( time(), $GLOBALS['hub_test_next_scheduled'][ Job_Queue::HOOK ], 'The background run waits for the browser.' );
			$this->assertSame( 5, Job_Queue::all()[ $ids[0] ]['user'] );

			$this->assertTrue( Job_Queue::claim( $ids[0] ) );
			$this->assertFalse( Job_Queue::claim( $ids[0] ), 'A running job is not started twice.' );
			$this->assertTrue( Job_Queue::claim( '' ), 'Requests outside a queued bulk action run as usual.' );
			$this->assertTrue( Job_Queue::claim( 'unknown' ) );

			$queue                          = Job_Queue::all();
			$queue[ $ids[0] ]['started']    = time() - Job_Queue::STALE - 1;
			$GLOBALS['hub_test_options'][ Job_Queue::OPTION ] = $queue;
			$this->assertTrue( Job_Queue::claim( $ids[0] ), 'An abandoned job can be taken over.' );

			Job_Queue::finish( $ids[0] );
			Job_Queue::finish( 'unknown' );
			$this->assertSame( array( $ids[1] ), array_keys( Job_Queue::all() ) );

			Job_Queue::finish( $ids[1] );
			$this->assertArrayNotHasKey( Job_Queue::OPTION, $GLOBALS['hub_test_options'], 'An empty queue removes its option…' );
			$this->assertArrayNotHasKey( Job_Queue::HOOK, $GLOBALS['hub_test_next_scheduled'], '…and its cron event.' );
		}

		public function test_background_run_acts_as_the_user_who_queued(): void {
			$this->api->record = true;
			$queue             = new Job_Queue( $this->api );
			$jobs              = array();
			for ( $i = 0; $i < Job_Queue::BATCH + 2; $i++ ) {
				$jobs[] = array(
					'op'      => 0 === $i ? 'install' : 'update',
					'repo'    => "p$i",
					'version' => '1.0.0',
				);
			}
			$ids = Job_Queue::add( $jobs, 9 );
			Job_Queue::claim( $ids[1] );
			$before = \PluginHub\get_current_user_id();

			$queue->process();

			$this->assertSame(
				array(
					array( 'install', 'p0', '1.0.0', true, 9 ),
					array( 'update', 'p2', '1.0.0', true, 9 ),
					array( 'update', 'p3', '1.0.0', true, 9 ),
					array( 'update', 'p4', '1.0.0', true, 9 ),
					array( 'update', 'p5', '1.0.0', true, 9 ),
				),
				$this->api->calls,
				'Jobs the browser runs are skipped; one run handles a batch.'
			);
			$this->assertSame( $before, end( $GLOBALS['hub_test_user_log'] ), 'The previous user is restored.' );
			$this->assertSame( array( $ids[1], $ids[6] ), array_keys( Job_Queue::all() ) );
			$this->assertNotFalse( \PluginHub\wp_next_scheduled( Job_Queue::HOOK ), 'The rest runs later.' );
		}

		public function test_background_run_checks_capabilities(): void {
			$this->api->record        = true;
			$GLOBALS['hub_test_caps'] = array( 'update_plugins' );
			Job_Queue::add(
				array(
					array(
						'op'      => 'install',
						'repo'    => 'a',
						'version' => '1.0.0',
					),
					array(
						'op'      => 'update',
						'repo'    => 'b',
						'version' => '1.0.0',
					),
				),
				3
			);

			( new Job_Queue( $this->api ) )->process();

			$this->assertSame( array( array( 'update', 'b', '1.0.0', true, 3 ) ), $this->api->calls );
			$this->assertSame( 0, Job_Queue::count(), 'A job the user may no longer run is dropped.' );
		}

		public function test_queue_ajax_validates_every_job(): void {
			$queue = new Job_Queue( $this->api );

			$_POST = array(
				'jobs' => array(
					array(
						'op'      => 'update',
						'repo'    => 'alpha',
						'version' => '1.2.0',
					),
				),
			);
			$halt  = $this->halt( fn() => $queue->ajax_queue() );
			$this->assertSame( 'json_success', $halt->kind );
			$this->assertCount( 1, $halt->data );
			$this->assertSame( 7, Job_Queue::all()[ $halt->data[0] ]['user'] );

			foreach ( array(
				array( 'op' => 'delete', 'repo' => 'alpha', 'version' => '1.0.0' ),
				array( 'op' => 'update', 'repo' => '../x', 'version' => '1.0.0' ),
				array( 'op' => 'update', 'repo' => 'alpha', 'version' => 'latest' ),
				'not an array',
			) as $job ) {
				$_POST = array( 'jobs' => array( $job ) );
				$this->assertSame( 'Invalid plugin information.', $this->halt( fn() => $queue->ajax_queue() )->data );
			}

			$GLOBALS['hub_test_caps'] = array( 'update_plugins' );
			$_POST                    = array( 'jobs' => array( array( 'op' => 'install', 'repo' => 'alpha', 'version' => '1.0.0' ) ) );
			$this->assertSame( 'You do not have permission.', $this->halt( fn() => $queue->ajax_queue() )->data );
		}

		public function test_ajax_handlers_finish_their_queued_job(): void {
			$ids   = Job_Queue::add(
				array(
					array(
						'op'      => 'install',
						'repo'    => 'alpha',
						'version' => '9.9.9',
					),
				),
				7
			);
			$_POST = array(
				'repo'      => 'alpha',
				'version'   => '9.9.9',
				'queue_job' => $ids[0],
			);

			$halt = $this->halt( fn() => $this->api->ajax_install_github_plugin() );

			$this->assertSame( 'The requested plugin version is not in the trusted catalog.', $halt->data );
			$this->assertSame( 0, Job_Queue::count(), 'A finished job is removed even when it failed.' );

			$ids                      = Job_Queue::add( array( array( 'op' => 'update', 'repo' => 'alpha', 'version' => '1.2.0' ) ), 7 );
			$_POST['queue_job']       = $ids[0];
			Job_Queue::claim( $ids[0] );
			$this->assertSame( 'This operation is already running in the background.', $this->halt( fn() => $this->api->ajax_update_github_plugin() )->data );
			$this->assertSame( 1, Job_Queue::count() );
		}

		// ---------------------------------------------------- REST and abilities

		public function test_remote_api_describes_plugins(): void {
			$this->api->catalog   = array(
				$this->repo( 'alpha', '1.2.0', array( 'yanked' => array( '1.0.0' => 'Bug.' ), 'abandoned' => 'Old.', 'replaced_by' => 'beta' ) ),
				$this->repo( 'beta', '0.0.0', array( 'available' => false, 'display_name' => '' ) ),
			);
			$this->api->installed = array( 'alpha' => '1.0.0' );
			$this->api->active    = array( 'alpha' );
			$GLOBALS['hub_test_options']['plugin_hub_autoupdate_plugins'] = array( 'alpha' );
			$GLOBALS['hub_test_options']['plugin_hub_pins']               = array( 'alpha' => '1.x' );

			$list = ( new Remote_API( $this->api ) )->list_plugins();

			$this->assertSame(
				array(
					'repo'                  => 'alpha',
					'name'                  => 'Alpha',
					'description'           => '',
					'repo_url'              => 'https://github.com/Open-WP-Club/alpha',
					'latest'                => '1.2.0',
					'installed'             => true,
					'version'               => '1.0.0',
					'active'                => true,
					'network_active'        => false,
					'update_available'      => true,
					'update_allowed'        => true,
					'update_blocked_reason' => '',
					'compatibility_issues'  => array(),
					'pin'                   => '1.x',
					'autoupdate'            => true,
					'withdrawn'             => true,
					'withdrawn_reason'      => 'Bug.',
					'abandoned'             => true,
					'abandoned_note'        => 'Old.',
					'replaced_by'           => 'beta',
				),
				$list[0]
			);
			$this->assertSame( 'beta', $list[1]['name'], 'The repository name stands in for a missing display name.' );
			$this->assertNull( $list[1]['latest'], 'No published release.' );
			$this->assertNull( $list[1]['version'] );
			$this->assertFalse( $list[1]['installed'] );
		}

		public function test_remote_api_operations_and_errors(): void {
			$this->api->record    = true;
			$this->api->installed = array( 'alpha' => '1.0.0' );
			$remote               = new Remote_API( $this->api );

			$this->assertSame( 404, $remote->get_plugin( 'zeta' )->get_error_data()['status'] );

			$this->assertSame( 'alpha', $remote->run( 'update', 'ALPHA' )['repo'], 'Names match case-insensitively.' );
			$remote->run( 'rollback', 'alpha', array( 'version' => '0.9.0' ) );
			$remote->run( 'install', 'alpha' );
			$this->assertSame(
				array(
					array( 'update', 'alpha', '1.2.0', true, 7 ),
					array( 'rollback', 'alpha', '0.9.0', true, 7 ),
					array( 'install', 'alpha', '1.2.0', true, 7 ),
				),
				$this->api->calls
			);

			$GLOBALS['hub_test_options']['plugin_hub_pins'] = array( 'alpha' => '1.0.0' );
			$error = $remote->run( 'update', 'alpha' );
			$this->assertSame( 'plugin_hub_update_blocked', $error->get_error_code() );
			$this->assertSame( 'Update to 1.2.0 is blocked by the pin 1.0.0.', $error->get_error_message() );
			$this->assertSame( 409, $error->get_error_data()['status'] );

			$this->api->installed = array( 'alpha' => '1.2.0' );
			$this->assertSame( 'plugin_hub_current', $remote->run( 'update', 'alpha' )->get_error_code() );
			$this->api->installed = array();
			$this->assertSame( 'plugin_hub_not_installed', $remote->run( 'update', 'alpha' )->get_error_code() );

			$this->api->result = new \WP_Error( 'plugin_hub_untrusted', 'x', array( 'extra' => 1 ) );
			$error             = $remote->run( 'install', 'alpha' );
			$this->assertSame( array( 'extra' => 1, 'status' => 404 ), $error->get_error_data() );
			$this->api->result = new \WP_Error( 'plugin_hub_invalid_pin', 'x' );
			$this->assertSame( 400, $remote->run( 'install', 'alpha' )->get_error_data()['status'] );
			$this->assertSame( 400, $remote->run( 'explode', 'alpha' )->get_error_data()['status'] );

			$this->api->record = false;
			$this->assertSame( 'plugin_hub_invalid_pin', $remote->run( 'pin', 'alpha', array( 'pin' => 'nope' ) )->get_error_code() );
		}

		public function test_remote_api_capabilities(): void {
			$remote = new Remote_API( $this->api );

			$GLOBALS['hub_test_caps'] = array( 'update_plugins' );
			$this->assertTrue( $remote->can( 'read' ) );
			$this->assertTrue( $remote->can( 'rollback' ) );
			$this->assertFalse( $remote->can( 'install' ) );
			$this->assertFalse( $remote->can( 'activate' ) );
			$this->assertFalse( $remote->can( 'unknown' ) );

			$GLOBALS['hub_test_caps'] = array( 'install_plugins', 'activate_plugins' );
			$this->assertFalse( $remote->can( 'read' ) );
			$this->assertTrue( $remote->can( 'install' ) );
			$this->assertTrue( $remote->can( 'deactivate' ) );
			$this->assertFalse( $remote->can( 'deactivate', true ), 'Network-wide changes need manage_network_plugins.' );
		}

		public function test_remote_api_registers_routes_and_abilities(): void {
			$remote = new Remote_API( $this->api );
			$remote->register_routes();
			$remote->register_category();
			$remote->register_abilities();

			$routes = array_keys( $GLOBALS['hub_test_rest_routes'] );
			foreach ( array( '/plugins', '/plugins/(?P<repo>[A-Za-z0-9._-]+)', '/plugins/(?P<repo>[A-Za-z0-9._-]+)/diff', '/plugins/(?P<repo>[A-Za-z0-9._-]+)/update', '/plugins/(?P<repo>[A-Za-z0-9._-]+)/rollback', '/plugins/(?P<repo>[A-Za-z0-9._-]+)/pin' ) as $route ) {
				$this->assertContains( 'plugin-hub/v1' . $route, $routes );
			}
			$this->assertSame( 'POST', $GLOBALS['hub_test_rest_routes']['plugin-hub/v1/plugins/(?P<repo>[A-Za-z0-9._-]+)/update']['methods'] );
			$this->assertTrue( $GLOBALS['hub_test_rest_routes']['plugin-hub/v1/plugins/(?P<repo>[A-Za-z0-9._-]+)/rollback']['args']['version']['required'] );

			$this->assertArrayHasKey( 'plugin-hub', $GLOBALS['hub_test_ability_categories'] );
			$this->assertSame(
				array( 'plugin-hub/list-plugins', 'plugin-hub/get-plugin', 'plugin-hub/compare-release', 'plugin-hub/install-plugin', 'plugin-hub/update-plugin', 'plugin-hub/rollback-plugin' ),
				array_keys( $GLOBALS['hub_test_abilities'] )
			);
			$list = $GLOBALS['hub_test_abilities']['plugin-hub/list-plugins'];
			$this->assertArrayNotHasKey( 'input_schema', $list, 'Listing takes no input.' );
			$this->assertTrue( $list['meta']['annotations']['readonly'] );
			$this->assertTrue( $list['meta']['show_in_rest'] );
			$this->assertSame( 'plugin-hub', $list['category'] );
			$this->assertSame( array( 'repo', 'version' ), $GLOBALS['hub_test_abilities']['plugin-hub/rollback-plugin']['input_schema']['required'] );
			$this->assertTrue( $GLOBALS['hub_test_abilities']['plugin-hub/rollback-plugin']['meta']['annotations']['destructive'] );

			$this->assertSame( 'alpha', ( $list['execute_callback'] )()[0]['repo'] );
			$GLOBALS['hub_test_caps'] = array();
			$this->assertFalse( ( $list['permission_callback'] )() );
		}
	}
}
