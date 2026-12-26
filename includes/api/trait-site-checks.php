<?php
/**
 * The post-update health check (loopback requests) and automatic rollback.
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
 * The post-update health check (loopback requests) and automatic rollback.
 *
 * @since 1.9.0
 */
trait API_Site_Checks {

	/**
	 * Request key front-end pages and decide whether the site still works.
	 *
	 * A request that cannot be made at all (loopback blocked) is inconclusive
	 * and counts as healthy, so a hosting restriction never causes rollbacks.
	 *
	 * @since 1.8.0
	 * @return bool False when a page answers with a fatal error.
	 */
	public function check_site_health() {
		foreach ( $this->get_health_check_urls() as $url ) {
			$response = $this->request_health_page( $url );

			if ( is_wp_error( $response ) ) {
				$this->log( 'Health check could not reach ' . $url . ': ' . $response->get_error_message() );
				continue;
			}

			if ( ! Policy::is_healthy_response( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ) ) ) {
				$this->log( 'Health check failed for ' . $url . ' with HTTP ' . wp_remote_retrieve_response_code( $response ) );
				return false;
			}
		}

		return true;
	}

	/**
	 * Pages the post-update health check loads.
	 *
	 * @since  1.9.0
	 * @access private
	 * @return array
	 */
	private function get_health_check_urls() {
		return (array) apply_filters( 'plugin_hub_health_check_urls', array( home_url( '/' ), site_url( 'wp-login.php' ) ) );
	}

	/**
	 * Load one page for the health check (a loopback request).
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  string $url Page URL.
	 * @return array|\WP_Error
	 */
	private function request_health_page( $url ) {
		return wp_remote_get(
			add_query_arg( 'plugin_hub_health', (string) time(), $url ),
			array(
				'timeout'     => 15,
				'redirection' => 3,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
				'cookies'     => array(),
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
	}

	/**
	 * Whether the health check can actually see the site.
	 *
	 * The function check_site_health() treats an unreachable page as healthy so blocked
	 * loopbacks never cause rollbacks; Site Health reports that case instead.
	 *
	 * @since 1.9.0
	 * @return string ok, unreachable or broken.
	 */
	public function loopback_status() {
		$status = 'ok';

		foreach ( $this->get_health_check_urls() as $url ) {
			$response = $this->request_health_page( $url );

			if ( is_wp_error( $response ) ) {
				$status = 'unreachable';
				continue;
			}

			if ( ! Policy::is_healthy_response( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ) ) ) {
				return 'broken';
			}
		}

		return $status;
	}

	/**
	 * Restore the previous version after a failed health check.
	 *
	 * Uses the local backup first and falls back to the previous GitHub release.
	 *
	 * @since  1.8.0
	 * @access private
	 * @param  array  $repo             Catalog repository.
	 * @param  string $previous_version Version to restore.
	 * @param  string $backup_id        Backup created before the update.
	 * @return bool
	 */
	private function auto_rollback( $repo, $previous_version, $backup_id ) {
		if ( '' !== $backup_id ) {
			$restored = Backups::restore( $backup_id );
			if ( true === $restored ) {
				$this->forget_installed_plugins();
				return true;
			}
			$this->log( 'Restoring the local backup failed: ' . ( is_wp_error( $restored ) ? $restored->get_error_message() : 'unknown error' ) );
		}

		$result = $this->perform_plugin_upgrade( $repo, $previous_version, true );
		$this->forget_installed_plugins();

		return true === $result && 0 === version_compare( $this->get_installed_plugin_version( $repo['name'] ), $previous_version );
	}
}
