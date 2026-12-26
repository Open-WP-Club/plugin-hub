<?php
/**
 * The Open WP Club catalog and its integration with the WordPress update system.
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
 * The Open WP Club catalog and its integration with the WordPress update system.
 *
 * @since 1.9.0
 */
trait API_Catalog {

	/**
	 * Record of plugins Plugin Hub installed (loaded on first use).
	 *
	 * @since  1.0.0
	 * @access private
	 * @return array
	 */
	private function load_github_plugins() {
		if ( null === $this->github_plugins ) {
			$stored               = get_option( 'plugin_hub_github_plugins', array() );
			$this->github_plugins = is_array( $stored ) ? $stored : array();
		}
		return $this->github_plugins;
	}

	/**
	 * Get organization repositories from the product catalog.
	 *
	 * @since  1.0.0
	 * @return array Array of repository data.
	 */
	public function get_org_repos() {
		$cached_data = get_transient( $this->cache_key );
		if ( false !== $cached_data && is_array( $cached_data ) ) {
			return $cached_data;
		}

		if ( false !== get_transient( $this->catalog_retry_key ) ) {
			return $this->get_last_known_repos();
		}

		$response = wp_safe_remote_get(
			$this->catalog_url,
			array(
				'timeout'             => 15,
				'redirection'         => 3,
				'limit_response_size' => $this->maximum_catalog_size,
			)
		);
		if ( is_wp_error( $response ) ) {
			$this->log( 'Error fetching catalog file: ' . $response->get_error_message() );
			set_transient( $this->catalog_retry_key, true, 5 * MINUTE_IN_SECONDS );
			return $this->get_last_known_repos();
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			$this->log( 'Unexpected HTTP status ' . $status_code . ' fetching plugin catalog.' );
			set_transient( $this->catalog_retry_key, true, 5 * MINUTE_IN_SECONDS );
			return $this->get_last_known_repos();
		}

		$catalog = json_decode( wp_remote_retrieve_body( $response ), true );
		$repos   = $this->parse_catalog_content( $catalog );

		if ( empty( $repos ) ) {
			$this->log( 'The plugin catalog was empty or invalid; using the last known catalog.' );
			set_transient( $this->catalog_retry_key, true, 5 * MINUTE_IN_SECONDS );
			return $this->get_last_known_repos();
		}

		$supporters = Sponsorship::validate( $catalog['sponsorship'] ?? null );
		if ( null !== $supporters ) {
			update_option( 'plugin_hub_supporters', $supporters, false );
		}

		delete_transient( $this->catalog_retry_key );
		set_transient( $this->cache_key, $repos, $this->cache_expiration );
		update_option( 'plugin_hub_last_known_repos', $repos, false );

		return $repos;
	}

	/**
	 * Parse catalog.json content into repository array.
	 *
	 * Only entries of type "plugin" are installable through Plugin Hub;
	 * apps, websites, and internal tooling in the catalog are ignored.
	 *
	 * @since  1.0.0
	 * @access private
	 * @param  string|array $catalog_content The catalog.json body, or the already decoded catalog.
	 * @return array                         Array of repository data.
	 */
	private function parse_catalog_content( $catalog_content ) {
		$catalog = is_array( $catalog_content ) ? $catalog_content : json_decode( (string) $catalog_content, true );
		if ( ! is_array( $catalog ) || empty( $catalog['products'] ) || ! is_array( $catalog['products'] ) ) {
			return array();
		}

		$repos = array();

		foreach ( $catalog['products'] as $product ) {
			if ( ! is_array( $product ) || 'plugin' !== ( $product['type'] ?? '' ) ) {
				continue;
			}

			$name     = trim( (string) ( $product['repo_name'] ?? '' ) );
			$version  = trim( (string) ( $product['version'] ?? '' ) );
			$repo_url = esc_url_raw( trim( (string) ( $product['repo_url'] ?? '' ) ), array( 'https' ) );

			if ( ! $this->is_valid_repo_name( $name ) || ! $this->is_catalog_repo_url( $repo_url, $name ) ) {
				$this->log( 'Skipped invalid catalog entry for repository: ' . sanitize_text_field( $name ) );
				continue;
			}

			$repos[ strtolower( $name ) ] = array(
				'name'         => $name,
				'display_name' => sanitize_text_field( trim( (string) ( $product['display_name'] ?? '' ) ) ),
				'description'  => sanitize_textarea_field( trim( (string) ( $product['description'] ?? '' ) ) ),
				'version'      => sanitize_text_field( $version ),
				'repo_url'     => $repo_url,
				'available'    => $this->is_valid_version( $version ),
				'requires'     => $this->catalog_requirement( $product['requires'] ?? '' ),
				'tested'       => $this->catalog_requirement( $product['tested'] ?? '' ),
				'requires_php' => $this->catalog_requirement( $product['requires_php'] ?? '' ),
				'sha256'       => preg_match( '/^[a-f0-9]{64}$/D', strtolower( trim( (string) ( $product['sha256'] ?? '' ) ) ) ) ? strtolower( trim( (string) $product['sha256'] ) ) : '',
				'yanked'       => $this->catalog_yanked( $product['yanked'] ?? array() ),
				'abandoned'    => $this->catalog_abandoned( $product['abandoned'] ?? false ),
				'replaced_by'  => $this->is_valid_repo_name( (string) ( $product['replaced_by'] ?? '' ) ) ? (string) $product['replaced_by'] : '',
			);
		}

		return array_values( $repos );
	}

	/**
	 * Normalise the catalog's list of withdrawn ("yanked") releases.
	 *
	 * Accepts a list of versions or an object mapping each version to the
	 * reason it was withdrawn.
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  mixed $value Raw catalog value.
	 * @return array<string, string> Version => reason (may be empty).
	 */
	private function catalog_yanked( $value ) {
		$yanked = array();
		if ( ! is_array( $value ) ) {
			return $yanked;
		}

		foreach ( $value as $key => $item ) {
			$version = is_int( $key ) ? $item : $key;
			$reason  = is_int( $key ) ? '' : $item;
			if ( ! is_scalar( $version ) || ! $this->is_valid_version( ltrim( trim( (string) $version ), 'vV' ) ) ) {
				continue;
			}
			$yanked[ ltrim( trim( (string) $version ), 'vV' ) ] = is_scalar( $reason ) ? sanitize_text_field( (string) $reason ) : '';
			if ( count( $yanked ) >= 100 ) {
				break;
			}
		}

		return $yanked;
	}

	/**
	 * Normalise the catalog's "abandoned" flag: true, or a short explanation.
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  mixed $value Raw catalog value.
	 * @return string|false The explanation ('' when none), or false when maintained.
	 */
	private function catalog_abandoned( $value ) {
		if ( true === $value ) {
			return '';
		}
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			return sanitize_text_field( $value );
		}
		return false;
	}

	/**
	 * Normalise an optional WordPress or PHP version requirement from the catalog.
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  mixed $value Raw catalog value.
	 * @return string       A `major.minor[.patch]` version, or an empty string.
	 */
	private function catalog_requirement( $value ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		return preg_match( '/^\d+\.\d+(?:\.\d+)?$/D', $value ) ? $value : '';
	}

	/**
	 * Requirement fields reported to WordPress for a catalog plugin.
	 *
	 * The catalog may publish `requires`, `tested` and `requires_php` per
	 * plugin; the Open WP Club defaults apply when it does not.
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  array $repo Catalog repository.
	 * @return array{requires: string, tested: string, requires_php: string}
	 */
	private function get_requirements( $repo ) {
		$defaults = array(
			'requires'     => self::DEFAULT_REQUIRES_WP,
			'tested'       => self::DEFAULT_TESTED_WP,
			'requires_php' => self::DEFAULT_REQUIRES_PHP,
		);

		foreach ( $defaults as $key => $default ) {
			if ( ! empty( $repo[ $key ] ) && is_string( $repo[ $key ] ) ) {
				$defaults[ $key ] = $repo[ $key ];
			}
		}

		return $defaults;
	}

	/**
	 * Return the last successfully validated catalog.
	 *
	 * @since 1.4.0
	 * @return array
	 */
	private function get_last_known_repos() {
		$repos = get_option( 'plugin_hub_last_known_repos', array() );
		return is_array( $repos ) ? $repos : array();
	}

	/**
	 * Validate that a catalog URL is the expected GitHub repository URL.
	 *
	 * @since 1.4.0
	 * @param string $url       Repository URL.
	 * @param string $repo_name Repository name.
	 * @return bool
	 */
	private function is_catalog_repo_url( $url, $repo_name ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );

		return 'github.com' === $host && 0 === strcasecmp( $path, PLUGIN_HUB_ORGANIZATION . '/' . $repo_name );
	}

	/**
	 * Find a repository in the validated catalog.
	 *
	 * @since 1.4.0
	 * @param string $repo_name Repository name.
	 * @return array|false
	 */
	private function get_catalog_repository( $repo_name ) {
		foreach ( $this->get_org_repos() as $repo ) {
			if ( isset( $repo['name'] ) && 0 === strcasecmp( $repo['name'], $repo_name ) ) {
				return $repo;
			}
		}

		return false;
	}

	/**
	 * Refresh the CSV cache.
	 *
	 * @since  1.0.0
	 * @return array Array of repository data.
	 */
	public function refresh_csv_cache() {
		delete_transient( $this->cache_key );
		delete_transient( $this->catalog_retry_key );
		return $this->get_org_repos();
	}

	/**
	 * Check if an update is available for a plugin.
	 *
	 * @since  1.0.0
	 * @param  array  $repo              Repository data.
	 * @param  string $installed_version Currently installed version.
	 * @return bool                      True if update available, false otherwise.
	 */
	public function is_update_available( $repo, $installed_version ) {
		return ! empty( $repo['available'] ) && 'Not Installed' !== $installed_version && version_compare( $repo['version'], $installed_version, '>' );
	}

	/**
	 * Check for plugin updates.
	 *
	 * @since  1.0.0
	 * @param  object $transient The update_plugins transient.
	 * @return object            Modified transient.
	 */
	public function check_for_plugin_updates( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$repos = $this->get_org_repos();

		foreach ( $repos as $repo ) {
			if ( empty( $repo['available'] ) ) {
				continue;
			}

			$plugin_file = $this->get_plugin_file( $repo['name'] );
			if ( ! $plugin_file ) {
				continue;
			}

			if ( ! isset( $transient->checked[ $plugin_file ] ) ) {
				continue;
			}

			$wp_version  = $transient->checked[ $plugin_file ];
			$csv_version = $repo['version'];

			if ( version_compare( $csv_version, $wp_version, '>' ) && $this->is_update_allowed( $repo, $wp_version ) ) {
				$package = $this->get_github_release_download_url( $repo['name'], $csv_version );

				if ( $package ) {
					$transient->response[ $plugin_file ] = $this->build_update_data( $repo, $plugin_file, $package );
				}
			}
		}

		return $transient;
	}

	/**
	 * Build update metadata in the format expected by WordPress core.
	 *
	 * @since 1.4.0
	 * @param array  $repo        Catalog repository data.
	 * @param string $plugin_file Plugin basename.
	 * @param string $package     Package URL.
	 * @return object
	 */
	private function build_update_data( $repo, $plugin_file, $package ) {
		return (object) array_merge(
			array(
				'id'          => $repo['repo_url'],
				'slug'        => $repo['name'],
				'plugin'      => $plugin_file,
				'new_version' => $repo['version'],
				'url'         => $repo['repo_url'],
				'package'     => $package,
			),
			$this->get_requirements( $repo )
		);
	}

	/**
	 * Supply the plugin details modal for this custom update source.
	 *
	 * @since 1.4.0
	 * @param false|object|array $result Current API result.
	 * @param string             $action API action.
	 * @param object             $args   API arguments.
	 * @return false|object|array
	 */
	public function get_plugin_information( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) ) {
			return $result;
		}

		$repo = $this->get_catalog_repository( sanitize_text_field( $args->slug ) );
		if ( ! $repo ) {
			return $result;
		}

		$package   = $this->get_github_release_download_url( $repo['name'], $repo['version'] );
		$changelog = $this->get_github_changelog( $repo['name'], '0.0.0', $repo['version'] );

		return (object) array_merge(
			array(
				'name'          => $repo['display_name'],
				'slug'          => $repo['name'],
				'version'       => $repo['version'],
				'author'        => '<a href="https://openwpclub.com">Open WP Club</a>',
				'homepage'      => $repo['repo_url'],
				'download_link' => $package ? $package : '',
				'sections'      => array(
					'description' => wpautop( esc_html( $repo['description'] ) ),
					'changelog'   => $changelog ? $changelog : esc_html__( 'No changelog is available.', 'plugin-hub' ),
				),
			),
			$this->get_requirements( $repo )
		);
	}

	/**
	 * Return the cached catalog without any network request.
	 *
	 * @since 1.8.0
	 * @return array
	 */
	public function get_cached_repos() {
		$cached = get_transient( $this->cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		return $this->get_last_known_repos();
	}

	/**
	 * Number of pending updates, computed without any network request.
	 *
	 * @since 1.8.0
	 * @return int
	 */
	public function count_pending_updates() {
		$count     = 0;
		$transient = get_site_transient( 'update_plugins' );
		$prefix    = 'https://github.com/' . PLUGIN_HUB_ORGANIZATION . '/';

		if ( is_object( $transient ) && ! empty( $transient->response ) && is_array( $transient->response ) ) {
			foreach ( $transient->response as $item ) {
				if ( is_object( $item ) && isset( $item->id ) && is_string( $item->id ) && 0 === strpos( $item->id, $prefix ) ) {
					++$count;
				}
			}
		}

		return $count + (int) get_option( 'plugin_hub_mu_update_count', 0 );
	}
}
