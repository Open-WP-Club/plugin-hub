<?php
/**
 * SHA-256 verification of downloaded packages.
 *
 * Part of PluginHub\API, split out of includes/api.php in 1.9.0. The methods
 * use the API object's properties; behaviour and signatures are unchanged.
 *
 * @package    PluginHub
 * @subpackage PluginHub/includes/api
 * @since      1.9.0
 */

namespace PluginHub;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SHA-256 verification of downloaded packages.
 *
 * @since 1.9.0
 */
trait API_Package_Integrity {

	/**
	 * Arm checksum verification for the package that is about to be downloaded.
	 *
	 * Only the catalog version carries a published checksum, so rollbacks to
	 * older releases are exempt.
	 *
	 * @since  1.8.0
	 * @access private
	 * @param  array  $repo    Catalog repository.
	 * @param  string $version Version being installed.
	 * @param  string $url     Package URL.
	 * @return true|\WP_Error
	 */
	private function begin_package_verification( $repo, $version, $url ) {
		$this->expected_checksum     = '';
		$this->expected_package_url  = '';
		$this->expected_package_repo = '';

		$expected = $this->get_expected_checksum( $repo, $version, $url );

		if ( '' === $expected && Settings::get( 'require_checksum' ) ) {
			return new \WP_Error( 'plugin_hub_no_checksum', __( 'This release has no published SHA-256 checksum, and checksum verification is required in the Plugin Hub settings.', 'plugin-hub' ) );
		}

		if ( '' !== $expected || Settings::get( 'require_attestation' ) ) {
			$this->expected_checksum     = $expected;
			$this->expected_package_url  = $url;
			$this->expected_package_repo = $repo['name'];
			add_filter( 'upgrader_pre_download', array( $this, 'verify_package_checksum' ), 10, 3 );
		}

		return true;
	}

	/**
	 * SHA-256 a package must match, or an empty string when none is published.
	 *
	 * The catalog publishes the checksum of its current version. Every release
	 * can also carry a `{repository}.zip.sha256` asset next to `{repository}.zip`
	 * (release.yml uploads one), which covers older versions and rollbacks.
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  array  $repo    Catalog repository.
	 * @param  string $version Version being installed.
	 * @param  string $url     Package URL.
	 * @return string
	 */
	private function get_expected_checksum( $repo, $version, $url ) {
		if ( 0 === version_compare( $repo['version'], $version ) && ! empty( $repo['sha256'] ) ) {
			return $repo['sha256'];
		}

		// A published .sha256 file describes the conventional zip asset only.
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( basename( $path ) !== $repo['name'] . '.zip' ) {
			return '';
		}

		return $this->get_release_checksum( $repo['name'], $version );
	}

	/**
	 * Read the `{repository}.zip.sha256` asset of a release.
	 *
	 * @since 1.9.0
	 * @param string $repo_name Repository name.
	 * @param string $version   Release version.
	 * @return string Lower-case hex SHA-256, or an empty string when none is published.
	 */
	public function get_release_checksum( $repo_name, $version ) {
		if ( ! $this->is_valid_repo_name( $repo_name ) || ! $this->is_valid_version( $version ) ) {
			return '';
		}

		$cache_key = 'plugin_hub_sha_' . md5( strtolower( $repo_name ) . ':' . $version );
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) ) {
			return 'none' === $cached ? '' : $cached;
		}

		$checksum = '';
		foreach ( array( $version, 'v' . $version ) as $tag ) {
			$response = wp_safe_remote_get(
				'https://github.com/' . PLUGIN_HUB_ORGANIZATION . '/' . $repo_name . '/releases/download/' . rawurlencode( $tag ) . '/' . rawurlencode( $repo_name . '.zip.sha256' ),
				array(
					'timeout'             => 10,
					'redirection'         => 5,
					'limit_response_size' => 4096,
					'headers'             => array( 'User-Agent' => 'Plugin-Hub/' . PLUGIN_HUB_VERSION ),
				)
			);

			if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) && preg_match( '/^\s*([A-Fa-f0-9]{64})\b/', (string) wp_remote_retrieve_body( $response ), $match ) ) {
				$checksum = strtolower( $match[1] );
				break;
			}
		}

		// A release's assets do not change, so a found checksum is kept longer.
		set_transient( $cache_key, '' === $checksum ? 'none' : $checksum, '' === $checksum ? HOUR_IN_SECONDS : DAY_IN_SECONDS );

		return $checksum;
	}

	/**
	 * Disarm checksum verification.
	 *
	 * @since  1.8.0
	 * @access private
	 */
	private function end_package_verification() {
		remove_filter( 'upgrader_pre_download', array( $this, 'verify_package_checksum' ), 10 );
		$this->package_error         = null;
		$this->expected_checksum     = '';
		$this->expected_package_url  = '';
		$this->expected_package_repo = '';
	}

	/**
	 * Download the package ourselves and compare its SHA-256 with the catalog.
	 *
	 * @since 1.8.0
	 * @param bool|\WP_Error|string $reply   Existing reply.
	 * @param string                $package Package URL.
	 * @param \WP_Upgrader|null     $upgrader Upgrader instance (unused).
	 * @return bool|\WP_Error|string
	 */
	public function verify_package_checksum( $reply, $package, $upgrader = null ) {
		unset( $upgrader );

		if ( '' === $this->expected_package_url || $package !== $this->expected_package_url ) {
			return $reply;
		}

		$file = $this->download_and_verify( $package, $this->expected_checksum, $this->expected_package_repo );
		if ( is_wp_error( $file ) ) {
			$this->package_error = $file;
		}

		return $file;
	}

	/**
	 * Turn what Plugin_Upgrader returned into true, false or the real error.
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  mixed  $result Upgrader return value.
	 * @param  object $skin   Upgrader skin.
	 * @return true|false|\WP_Error
	 */
	private function upgrader_outcome( $result, $skin ) {
		if ( true === $result || is_wp_error( $result ) ) {
			return $result;
		}

		if ( is_wp_error( $this->package_error ) ) {
			return $this->package_error;
		}

		if ( method_exists( $skin, 'get_errors' ) ) {
			$errors = $skin->get_errors();
			if ( is_wp_error( $errors ) && $errors->has_errors() ) {
				return $errors;
			}
		}

		return empty( $result ) ? false : $result;
	}

	/**
	 * Download a package and compare its SHA-256; check its build attestation
	 * when the settings require one.
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  string $package   Package URL.
	 * @param  string $expected  Expected lower-case hex SHA-256, or '' to skip the comparison.
	 * @param  string $repo_name Repository the package must be built from ('' skips the attestation).
	 * @return string|\WP_Error Path of the verified download.
	 */
	private function download_and_verify( $package, $expected, $repo_name = '' ) {
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$file = download_url( $package );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$actual = hash_file( 'sha256', $file );
		if ( false === $actual || ( '' !== $expected && ! hash_equals( $expected, strtolower( $actual ) ) ) ) {
			wp_delete_file( $file );
			return new \WP_Error( 'plugin_hub_checksum_mismatch', __( 'The downloaded package does not match the SHA-256 checksum published in the catalog. The installation was cancelled.', 'plugin-hub' ) );
		}

		if ( '' !== $repo_name && Settings::get( 'require_attestation' ) ) {
			$attested = $this->verify_attestation( $repo_name, strtolower( $actual ) );
			if ( is_wp_error( $attested ) ) {
				wp_delete_file( $file );
				/* translators: %s: Why the attestation was refused. */
				return new \WP_Error( $attested->get_error_code(), sprintf( __( 'The package has no valid build attestation, which the Plugin Hub settings require. %s', 'plugin-hub' ), $attested->get_error_message() ) );
			}
		}

		return $file;
	}

	/**
	 * Check the GitHub build provenance attestation of a package.
	 *
	 * @since 1.9.0
	 * @param string $repo_name Repository the package must be built from.
	 * @param string $sha256    Lower-case hex SHA-256 of the package.
	 * @return true|\WP_Error
	 */
	public function verify_attestation( $repo_name, $sha256 ) {
		if ( ! $this->is_valid_repo_name( $repo_name ) || ! preg_match( '/^[a-f0-9]{64}$/D', (string) $sha256 ) ) {
			return new \WP_Error( 'plugin_hub_invalid', __( 'Invalid plugin information.', 'plugin-hub' ) );
		}

		$cache_key = 'plugin_hub_att_' . md5( strtolower( $repo_name ) . ':' . $sha256 );
		if ( 'ok' === get_transient( $cache_key ) ) {
			return true;
		}

		$response = $this->github_api_get( 'https://api.github.com/repos/' . PLUGIN_HUB_ORGANIZATION . '/' . $repo_name . '/attestations/sha256:' . $sha256 . '?predicate_type=provenance&per_page=10' );
		if ( is_wp_error( $response ) || ! in_array( (int) $response['code'], array( 200, 404 ), true ) ) {
			return new \WP_Error( 'plugin_hub_attestation_unavailable', __( 'GitHub did not return the build attestations.', 'plugin-hub' ) );
		}

		$data         = 200 === (int) $response['code'] ? json_decode( (string) $response['body'], true ) : array();
		$attestations = is_array( $data ) ? (array) ( $data['attestations'] ?? array() ) : array();
		if ( ! $attestations ) {
			return new \WP_Error( 'plugin_hub_no_attestation', __( 'No build attestation was published for this package.', 'plugin-hub' ) );
		}

		$repository = 'https://github.com/' . PLUGIN_HUB_ORGANIZATION . '/' . $repo_name;
		$error      = new \WP_Error( 'plugin_hub_no_attestation', __( 'No build attestation was published for this package.', 'plugin-hub' ) );
		foreach ( array_slice( $attestations, 0, 10 ) as $attestation ) {
			$bundle = is_array( $attestation['bundle'] ?? null ) ? $attestation['bundle'] : $this->fetch_attestation_bundle( (string) ( $attestation['bundle_url'] ?? '' ) );
			if ( ! is_array( $bundle ) ) {
				continue;
			}
			$result = Attestation::verify_bundle( $bundle, $sha256, $repository );
			if ( true === $result ) {
				set_transient( $cache_key, 'ok', WEEK_IN_SECONDS );
				return true;
			}
			$error = $result;
		}

		return $error;
	}

	/**
	 * Download a stored attestation bundle (JSON, Snappy-compressed by GitHub).
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  string $url Bundle URL from the attestations API.
	 * @return array|null
	 */
	private function fetch_attestation_bundle( $url ) {
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return null;
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'limit_response_size' => 4 * 1024 * 1024,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body   = (string) wp_remote_retrieve_body( $response );
		$bundle = json_decode( $body, true );
		if ( ! is_array( $bundle ) ) {
			$decoded = Attestation::snappy_decode( $body );
			$bundle  = false !== $decoded ? json_decode( $decoded, true ) : null;
		}

		return is_array( $bundle ) ? $bundle : null;
	}
}
