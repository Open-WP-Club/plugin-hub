<?php
/**
 * GitHub requests: API calls with ETag revalidation, release URLs, release notes and the release list.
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
 * GitHub requests: API calls with ETag revalidation, release URLs, release notes and the release list.
 *
 * @since 1.9.0
 */
trait API_GitHub_Client {

	/**
	 * Get headers for GitHub API requests.
	 *
	 * Includes Authorization header when a token is configured.
	 *
	 * @since  1.3.0
	 * @return array Headers array for wp_remote_get().
	 */
	public function get_github_headers() {
		$headers = array(
			'Accept'               => 'application/vnd.github+json',
			'User-Agent'           => 'Plugin-Hub/' . PLUGIN_HUB_VERSION . '; ' . home_url( '/' ),
			'X-GitHub-Api-Version' => '2026-03-10',
		);

		$token = get_github_token();
		if ( ! empty( $token ) ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		return $headers;
	}

	/**
	 * GET a GitHub REST API URL, revalidating earlier answers with their ETag.
	 *
	 * GitHub does not count a `304 Not Modified` answer against the rate limit,
	 * so repeated checks for releases and the MU plugin tree stay cheap even
	 * without a token. The last body and its ETag are kept for a week.
	 *
	 * @since 1.9.0
	 * @param string $url     API URL.
	 * @param int    $timeout Timeout in seconds.
	 * @return array{code: int, body: string, cached: bool}|\WP_Error
	 */
	public function github_api_get( $url, $timeout = 15 ) {
		if ( isset( $this->api_memo[ $url ] ) ) {
			return $this->api_memo[ $url ];
		}

		// Answers differ with and without a token (private data, rate limits).
		$key     = 'plugin_hub_etag_' . md5( $url . '|' . ( '' !== get_github_token() ? 'token' : 'anonymous' ) );
		$stored  = get_transient( $key );
		$stored  = is_array( $stored ) && isset( $stored['etag'], $stored['body'] ) ? $stored : null;
		$headers = $this->get_github_headers();
		if ( $stored ) {
			$headers['If-None-Match'] = $stored['etag'];
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'headers'             => $headers,
				'timeout'             => $timeout,
				'redirection'         => 3,
				'limit_response_size' => 2097152,
			)
		);
		$this->track_rate_limit( $response );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 304 === $code && $stored ) {
			$result = array(
				'code'   => 200,
				'body'   => (string) $stored['body'],
				'cached' => true,
			);
		} else {
			$result = array(
				'code'   => $code,
				'body'   => (string) wp_remote_retrieve_body( $response ),
				'cached' => false,
			);

			$etag = (string) wp_remote_retrieve_header( $response, 'etag' );
			if ( 200 === $code && '' !== $etag && strlen( $result['body'] ) <= $this->maximum_etag_body ) {
				set_transient(
					$key,
					array(
						'etag' => $etag,
						'body' => $result['body'],
					),
					WEEK_IN_SECONDS
				);
			} elseif ( 200 === $code || 404 === $code ) {
				delete_transient( $key );
			}
		}

		// Only answers worth repeating are reused; a failure is retried next time.
		if ( 200 === $result['code'] ) {
			$this->api_memo[ $url ] = $result;
		}
		return $result;
	}

	/**
	 * Track GitHub API rate limit from response headers.
	 *
	 * @since  1.3.0
	 * @param  array|\WP_Error $response The wp_remote_get() response.
	 */
	public function track_rate_limit( $response ) {
		if ( is_wp_error( $response ) ) {
			return;
		}

		$remaining = wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' );
		$limit     = wp_remote_retrieve_header( $response, 'x-ratelimit-limit' );
		$reset     = wp_remote_retrieve_header( $response, 'x-ratelimit-reset' );

		if ( '' !== $remaining && '' !== $limit ) {
			set_transient(
				'plugin_hub_rate_limit',
				array(
					'remaining' => (int) $remaining,
					'limit'     => (int) $limit,
					'reset'     => (int) $reset,
				),
				5 * MINUTE_IN_SECONDS
			);
		}
	}

	/**
	 * Get GitHub release download URL.
	 *
	 * @since  1.0.0
	 * @param  string $repo_name Repository name.
	 * @param  string $version   Version number.
	 * @return string|bool            Download URL or false on failure.
	 */
	public function get_github_release_download_url( $repo_name, $version ) {
		if ( ! $this->is_valid_repo_name( $repo_name ) || ! $this->is_valid_version( $version ) || ! $this->get_catalog_repository( $repo_name ) ) {
			return false;
		}

		$cache_key  = 'plugin_hub_release_' . md5( strtolower( $repo_name ) . ':' . $version );
		$cached_url = get_transient( $cache_key );
		if ( is_string( $cached_url ) && $this->is_github_url( $cached_url ) ) {
			return $cached_url;
		}

		// Release assets follow a predictable public URL convention. Check it
		// before using the rate-limited GitHub REST API. Keep the version in the
		// URL so the downloaded package always matches the trusted CSV catalog.
		$direct_url = $this->get_direct_release_asset_url( $repo_name, $version );
		if ( $direct_url ) {
			set_transient( $cache_key, $direct_url, HOUR_IN_SECONDS );
			return $direct_url;
		}

		$release        = null;
		$tag_candidates = array( 'v' . $version, $version );

		foreach ( $tag_candidates as $tag ) {
			$api_url  = 'https://api.github.com/repos/' . PLUGIN_HUB_ORGANIZATION . '/' . $repo_name . '/releases/tags/' . rawurlencode( $tag );
			$response = $this->github_api_get( $api_url );

			if ( is_wp_error( $response ) ) {
				$this->log( 'Error fetching GitHub release: ' . $response->get_error_message() );
				return false;
			}

			$status_code = $response['code'];
			if ( 404 === $status_code ) {
				continue;
			}
			if ( 200 !== $status_code ) {
				$this->log( "Unexpected HTTP status {$status_code} fetching GitHub release for {$repo_name} {$tag}." );
				return false;
			}

			$release = json_decode( $response['body'], true );
			break;
		}

		if ( ! is_array( $release ) || ! empty( $release['draft'] ) ) {
			$this->log( "No valid published GitHub release found for {$repo_name} {$version}." );
			return false;
		}

		// Priority: asset named {repo-name}.zip > any .zip asset > zipball_url.
		if ( ! empty( $release['assets'] ) && is_array( $release['assets'] ) ) {
			$any_zip_url = false;

			foreach ( $release['assets'] as $asset ) {
				if ( ! empty( $asset['browser_download_url'] ) && ! empty( $asset['name'] ) && '.zip' === substr( $asset['name'], -4 ) && $this->is_github_url( $asset['browser_download_url'] ) ) {
					if ( $asset['name'] === $repo_name . '.zip' ) {
						$download_url = $asset['browser_download_url'];
						set_transient( $cache_key, $download_url, HOUR_IN_SECONDS );
						return $download_url;
					}
					if ( ! $any_zip_url ) {
						$any_zip_url = $asset['browser_download_url'];
					}
				}
			}

			if ( $any_zip_url ) {
				set_transient( $cache_key, $any_zip_url, HOUR_IN_SECONDS );
				return $any_zip_url;
			}
		}

		if ( isset( $release['zipball_url'] ) ) {
			if ( $this->is_github_url( $release['zipball_url'] ) ) {
				set_transient( $cache_key, $release['zipball_url'], HOUR_IN_SECONDS );
				return $release['zipball_url'];
			}
		}

		$this->log( "Unable to find download URL in GitHub API response for {$repo_name} v{$version}" );
		$this->log( 'GitHub API response: ' . wp_json_encode( $release ) );
		return false;
	}

	/**
	 * Find a conventionally named release asset without using the GitHub API.
	 *
	 * Open-WP-Club releases normally publish `{repository}.zip`. GitHub returns
	 * a redirect for an existing asset, so a HEAD request can verify the URL
	 * without downloading the archive or consuming the REST API rate limit.
	 *
	 * @since  1.4.0
	 * @param  string $repo_name Repository name.
	 * @param  string $version   Version number.
	 * @return string|bool       Direct asset URL or false when not found.
	 */
	private function get_direct_release_asset_url( $repo_name, $version ) {
		$tag_candidates = array( $version, 'v' . $version );

		foreach ( $tag_candidates as $tag ) {
			$download_url = 'https://github.com/' . PLUGIN_HUB_ORGANIZATION . '/' . $repo_name . '/releases/download/' . rawurlencode( $tag ) . '/' . rawurlencode( $repo_name . '.zip' );
			$response     = wp_safe_remote_head(
				$download_url,
				array(
					'timeout'     => 8,
					'redirection' => 0,
					'headers'     => array(
						'User-Agent' => 'Plugin-Hub/' . PLUGIN_HUB_VERSION,
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				continue;
			}

			$status_code = wp_remote_retrieve_response_code( $response );
			if ( $status_code >= 200 && $status_code < 400 ) {
				return $download_url;
			}
		}

		return false;
	}

	/**
	 * Publication time of a release, cached for twelve hours.
	 *
	 * @since 1.8.0
	 * @param string $repo    Repository name.
	 * @param string $version Release version.
	 * @return int Unix timestamp or 0 when unknown.
	 */
	public function get_release_published_at( $repo, $version ) {
		if ( ! $this->is_valid_repo_name( $repo ) || ! $this->is_valid_version( $version ) ) {
			return 0;
		}

		$cache_key = 'plugin_hub_relts_' . md5( strtolower( $repo ) . ':' . $version );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		$published = 0;
		foreach ( array( 'v' . $version, $version ) as $tag ) {
			$response = $this->github_api_get( 'https://api.github.com/repos/' . PLUGIN_HUB_ORGANIZATION . '/' . $repo . '/releases/tags/' . rawurlencode( $tag ) );

			if ( is_wp_error( $response ) || 200 !== $response['code'] ) {
				continue;
			}

			$release = json_decode( $response['body'], true );
			if ( is_array( $release ) && ! empty( $release['published_at'] ) ) {
				$published = (int) strtotime( (string) $release['published_at'] );
				break;
			}
		}

		set_transient( $cache_key, $published, $published > 0 ? 12 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS );

		return $published;
	}

	/**
	 * Check that GitHub answers and accepts the configured token.
	 *
	 * Uses the rate_limit endpoint, which does not count against the limit.
	 *
	 * @since 1.9.0
	 * @return array{status: string, remaining: int, limit: int} Status is token, anonymous, invalid_token or unreachable.
	 */
	public function check_github_access() {
		$has_token = '' !== get_github_token();
		$response  = wp_safe_remote_get(
			'https://api.github.com/rate_limit',
			array(
				'headers' => $this->get_github_headers(),
				'timeout' => 10,
			)
		);
		$result    = array(
			'status'    => 'unreachable',
			'remaining' => 0,
			'limit'     => 0,
		);

		if ( is_wp_error( $response ) ) {
			return $result;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $code && $has_token ) {
			$result['status'] = 'invalid_token';
			return $result;
		}
		if ( 200 !== $code ) {
			return $result;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$core = is_array( $data ) && isset( $data['resources']['core'] ) && is_array( $data['resources']['core'] ) ? $data['resources']['core'] : array();

		$result['status']    = $has_token ? 'token' : 'anonymous';
		$result['remaining'] = (int) ( $core['remaining'] ?? 0 );
		$result['limit']     = (int) ( $core['limit'] ?? 0 );

		return $result;
	}

	/**
	 * Get changelog from GitHub releases.
	 *
	 * @since  1.0.0
	 * @param  string $repo_name       Repository name.
	 * @param  string $current_version Current version.
	 * @param  string $new_version     New version.
	 * @return string|bool                  Changelog HTML or false on failure.
	 */
	public function get_github_changelog( $repo_name, $current_version, $new_version ) {
		if ( ! $this->is_valid_repo_name( $repo_name ) || ! $this->is_valid_version( $current_version ) || ! $this->is_valid_version( $new_version ) || ! $this->get_catalog_repository( $repo_name ) ) {
			return false;
		}

		$api_url  = 'https://api.github.com/repos/' . PLUGIN_HUB_ORGANIZATION . "/{$repo_name}/releases?per_page=30";
		$response = $this->github_api_get( $api_url );

		if ( is_wp_error( $response ) ) {
			$this->log( 'Error fetching GitHub releases: ' . $response->get_error_message() );
			return false;
		}

		$status_code = $response['code'];
		if ( 200 !== $status_code ) {
			$this->log( "Unexpected HTTP status {$status_code} fetching releases for {$repo_name}." );
			return false;
		}

		$releases = json_decode( $response['body'], true );

		if ( ! is_array( $releases ) ) {
			$this->log( "Invalid JSON response fetching changelog for {$repo_name}." );
			return false;
		}

		$changelog = '';
		foreach ( $releases as $release ) {
			if ( empty( $release['tag_name'] ) || ! isset( $release['body'] ) || ! empty( $release['draft'] ) ) {
				continue;
			}

			$release_version = ltrim( $release['tag_name'], 'v' );
			if ( ! $this->is_valid_version( $release_version ) ) {
				continue;
			}
			if (
				version_compare( $release_version, $current_version, '>' ) &&
				version_compare( $release_version, $new_version, '<=' )
			) {
				$changelog .= '<h4>Version ' . esc_html( $release_version ) . '</h4>';
				$changelog .= Markdown::to_html( (string) $release['body'] );
			}
		}

		return $changelog;
	}

	/**
	 * AJAX handler to get changelog.
	 *
	 * @since 1.0.0
	 */
	public function ajax_get_changelog() {
		check_ajax_referer( 'plugin-hub-nonce', 'nonce' );

		if ( ! current_user_can( 'install_plugins' ) ) {
			wp_send_json_error( esc_html__( 'You do not have permission to view changelogs.', 'plugin-hub' ) );
		}

		$repo_name       = isset( $_POST['repo'] ) ? sanitize_text_field( wp_unslash( $_POST['repo'] ) ) : '';
		$current_version = isset( $_POST['current_version'] ) ? sanitize_text_field( wp_unslash( $_POST['current_version'] ) ) : '';
		$new_version     = isset( $_POST['new_version'] ) ? sanitize_text_field( wp_unslash( $_POST['new_version'] ) ) : '';

		if ( empty( $repo_name ) || empty( $current_version ) || empty( $new_version ) || ! $this->is_valid_repo_name( $repo_name ) || ! $this->is_valid_version( $current_version ) || ! $this->is_valid_version( $new_version ) ) {
			wp_send_json_error( esc_html__( 'Invalid plugin information.', 'plugin-hub' ) );
		}

		$changelog = $this->get_github_changelog( $repo_name, $current_version, $new_version );

		if ( $changelog ) {
			wp_send_json_success( $changelog );
		}

		wp_send_json_error( esc_html__( 'Unable to fetch changelog.', 'plugin-hub' ) );
	}

	/**
	 * AJAX handler: return the last 10 GitHub releases for a plugin.
	 *
	 * @since 1.3.0
	 */
	public function ajax_get_plugin_releases() {
		check_ajax_referer( 'plugin-hub-nonce', 'nonce' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error( esc_html__( 'You do not have permission.', 'plugin-hub' ) );
		}

		$repo_name = isset( $_POST['repo'] ) ? sanitize_text_field( wp_unslash( $_POST['repo'] ) ) : '';

		if ( empty( $repo_name ) || ! $this->is_valid_repo_name( $repo_name ) ) {
			wp_send_json_error( esc_html__( 'Invalid plugin information.', 'plugin-hub' ) );
		}

		$catalog_repo = $this->get_catalog_repository( $repo_name );
		if ( ! $catalog_repo || ! $this->is_plugin_installed( $repo_name ) ) {
			wp_send_json_error( esc_html__( 'The requested plugin is not available for rollback.', 'plugin-hub' ) );
		}

		$response = $this->github_api_get( 'https://api.github.com/repos/' . PLUGIN_HUB_ORGANIZATION . "/{$repo_name}/releases?per_page=10" );

		if ( is_wp_error( $response ) || 200 !== $response['code'] ) {
			wp_send_json_error( esc_html__( 'Unable to fetch releases.', 'plugin-hub' ) );
		}

		$releases = json_decode( $response['body'], true );
		if ( ! is_array( $releases ) ) {
			wp_send_json_error( esc_html__( 'Unable to fetch releases.', 'plugin-hub' ) );
		}

		$current_version = $this->get_installed_plugin_version( $repo_name );
		$result          = array();

		foreach ( $releases as $release ) {
			if ( empty( $release['tag_name'] ) || ! empty( $release['draft'] ) ) {
				continue;
			}
			$version = ltrim( $release['tag_name'], 'v' );
			if ( ! $this->is_valid_version( $version ) ) {
				continue;
			}
			// Rollback only offers the current version (for context) and older releases.
			if ( version_compare( $version, $current_version, '>' ) ) {
				continue;
			}
			$result[] = array(
				'version'   => sanitize_text_field( $version ),
				'name'      => sanitize_text_field( ! empty( $release['name'] ) ? $release['name'] : $release['tag_name'] ),
				'date'      => ! empty( $release['published_at'] ) ? substr( $release['published_at'], 0, 10 ) : '',
				'current'   => ( 0 === version_compare( $version, $current_version ) ),
				'withdrawn' => null !== $this->get_withdrawn_reason( $catalog_repo, $version ),
			);
		}

		wp_send_json_success( $result );
	}
}
