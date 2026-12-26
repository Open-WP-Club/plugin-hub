<?php
/**
 * The API functionality of the plugin.
 *
 * @package    PluginHub
 * @subpackage PluginHub/includes
 * @since      1.0.0
 */

namespace PluginHub;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/sponsorship.php';
require_once __DIR__ . '/class-policy.php';
require_once __DIR__ . '/class-settings.php';
require_once __DIR__ . '/class-notifier.php';
require_once __DIR__ . '/class-backups.php';
require_once __DIR__ . '/class-markdown.php';
require_once __DIR__ . '/class-attestation.php';
require_once __DIR__ . '/class-job-queue.php';
require_once __DIR__ . '/api/trait-installed-plugins.php';
require_once __DIR__ . '/api/trait-github-client.php';
require_once __DIR__ . '/api/trait-catalog.php';
require_once __DIR__ . '/api/trait-update-policy.php';
require_once __DIR__ . '/api/trait-package-integrity.php';
require_once __DIR__ . '/api/trait-core-updates.php';
require_once __DIR__ . '/api/trait-site-checks.php';
require_once __DIR__ . '/api/trait-plugin-operations.php';
require_once __DIR__ . '/api/trait-activity-log.php';
require_once __DIR__ . '/api/trait-scheduled-updates.php';
require_once __DIR__ . '/api/trait-package-diff.php';

/**
 * API class.
 *
 * Handles all GitHub API interactions, plugin installations,
 * updates, and WordPress plugin management.
 *
 * @since 1.0.0
 */
class API {

	use API_Installed_Plugins;
	use API_GitHub_Client;
	use API_Catalog;
	use API_Update_Policy;
	use API_Package_Integrity;
	use API_Core_Updates;
	use API_Site_Checks;
	use API_Plugin_Operations;
	use API_Activity_Log;
	use API_Scheduled_Updates;
	use API_Package_Diff;

	/**
	 * Minimum WordPress version reported for catalog plugins without their own value.
	 *
	 * @since 1.9.0
	 * @var string
	 */
	const DEFAULT_REQUIRES_WP = '6.5';

	/**
	 * "Tested up to" reported for catalog plugins without their own value.
	 *
	 * @since 1.9.0
	 * @var string
	 */
	const DEFAULT_TESTED_WP = '7.2';

	/**
	 * Minimum PHP version reported for catalog plugins without their own value.
	 *
	 * @since 1.9.0
	 * @var string
	 */
	const DEFAULT_REQUIRES_PHP = '8.2';

	/**
	 * The catalog URL for plugin data.
	 *
	 * @since  1.0.0
	 * @access private
	 * @var    string
	 */
	private $catalog_url = '';

	/**
	 * Record of plugins Plugin Hub installed, loaded on first use.
	 *
	 * Only installs and deletes need it, so it is not read on every request
	 * (and its option is not autoloaded) since 1.9.0.
	 *
	 * @since  1.0.0
	 * @access private
	 * @var    array|null
	 */
	private $github_plugins = null;

	/**
	 * In-request cache of get_plugins() result.
	 *
	 * @since  1.3.0
	 * @access private
	 * @var    array|null
	 */
	private $installed_plugins_cache = null;

	/**
	 * In-request map of plugin directory slug to plugin basename.
	 *
	 * Built together with $installed_plugins_cache so slug lookups do not scan
	 * every installed plugin on each call.
	 *
	 * @since  1.9.0
	 * @access private
	 * @var    array|null
	 */
	private $plugin_files_by_slug = null;

	/**
	 * MU plugin manager, set by Main so cron can include MU plugins.
	 *
	 * @since  1.6.0
	 * @access private
	 * @var    MU_Plugins|null
	 */
	private $mu_plugins = null;

	/**
	 * Expected extraction directory while installing a GitHub package.
	 *
	 * @since 1.4.0
	 * @var string
	 */
	private $expected_package_slug = '';

	/**
	 * SHA-256 the next downloaded package must match (empty when not verified).
	 *
	 * @since 1.8.0
	 * @var string
	 */
	private $expected_checksum = '';

	/**
	 * Package URL the expected checksum applies to.
	 *
	 * @since 1.8.0
	 * @var string
	 */
	private $expected_package_url = '';

	/**
	 * Repository the armed package must be attested for.
	 *
	 * @since  1.9.0
	 * @access private
	 * @var    string
	 */
	private $expected_package_repo = '';

	/**
	 * True while Plugin Hub itself runs the upgrader.
	 *
	 * Lets the hooks that protect updates started elsewhere in WordPress (the
	 * Plugins screen, Dashboard > Updates) stay out of Plugin Hub's own work.
	 *
	 * @since 1.9.0
	 * @var bool
	 */
	private $own_operation = false;

	/**
	 * Error of the last refused package (checksum mismatch, failed download).
	 *
	 * WordPress' upgrader reports a refused download to its skin and returns
	 * an empty result, so the reason is kept here for the caller.
	 *
	 * @since 1.9.0
	 * @var \WP_Error|null
	 */
	private $package_error = null;

	/**
	 * Responses of GitHub API requests made during this request, by URL.
	 *
	 * @since 1.9.0
	 * @var array
	 */
	private $api_memo = array();

	/**
	 * Largest GitHub API body kept for ETag revalidation (512 KiB).
	 *
	 * @since 1.9.0
	 * @var int
	 */
	private $maximum_etag_body = 524288;

	/**
	 * Cache key for transients.
	 *
	 * @since  1.0.0
	 * @access private
	 * @var    string
	 */
	private $cache_key = 'plugin_hub_catalog_cache_v1';

	/**
	 * Short backoff after an unavailable or invalid catalog.
	 *
	 * @var string
	 */
	private $catalog_retry_key = 'plugin_hub_catalog_retry_v1';

	/**
	 * Cache expiration time in seconds.
	 *
	 * @since  1.0.0
	 * @access private
	 * @var    int
	 */
	private $cache_expiration = DAY_IN_SECONDS;

	/**
	 * Maximum accepted catalog size (one MiB).
	 *
	 * @since 1.4.0
	 * @var int
	 */
	private $maximum_catalog_size = 1048576;

	/**
	 * Log a debug message if WP_DEBUG is enabled.
	 *
	 * @since  1.2.0
	 * @param  string $message The message to log.
	 */
	public function log( $message ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'Plugin Hub: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentionally gated by WP_DEBUG.
		}
	}

	/**
	 * Validate a repository or plugin name.
	 *
	 * GitHub repo names only allow alphanumeric, hyphens, and underscores.
	 *
	 * @since  1.3.0
	 * @access private
	 * @param  string $name Name to validate.
	 * @return bool         True if the name contains only allowed characters.
	 */
	private function is_valid_repo_name( $name ) {
		return (bool) preg_match( '/^[a-zA-Z0-9_-]+$/', $name );
	}

	/**
	 * Validate a plugin version string.
	 *
	 * @since  1.3.0
	 * @access private
	 * @param  string $version Version string to validate.
	 * @return bool            True if the version string is in a valid format.
	 */
	private function is_valid_version( $version ) {
		return (bool) preg_match( '/^\d+(?:\.\d+){0,3}(?:[-_.][0-9A-Za-z][0-9A-Za-z._-]*)?$/D', $version );
	}

	/**
	 * Check whether a URL points to an allowed GitHub host.
	 *
	 * Prevents SSRF by ensuring plugin packages are only downloaded from
	 * known GitHub infrastructure.
	 *
	 * @since  1.3.0
	 * @access private
	 * @param  string $url URL to check.
	 * @return bool        True if the URL host is an allowed GitHub host.
	 */
	private function is_github_url( $url ) {
		$allowed_hosts = array( 'api.github.com', 'github.com', 'codeload.github.com', 'objects.githubusercontent.com' );
		$scheme        = wp_parse_url( $url, PHP_URL_SCHEME );
		$host          = wp_parse_url( $url, PHP_URL_HOST );

		return 'https' === $scheme && in_array( strtolower( (string) $host ), $allowed_hosts, true );
	}

	/**
	 * Attach the MU plugin manager used by the daily update check.
	 *
	 * @since 1.6.0
	 * @param MU_Plugins $mu_plugins MU plugin manager.
	 */
	public function set_mu_plugins( MU_Plugins $mu_plugins ) {
		$this->mu_plugins = $mu_plugins;
	}

	/**
	 * Initialize the class.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->catalog_url = 'https://raw.githubusercontent.com/' . PLUGIN_HUB_ORGANIZATION . '/.github/main/catalog.json';
	}
}
