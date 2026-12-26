<?php
/**
 * Pins, failed releases and dependencies that decide whether an update may run.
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
 * Pins, failed releases and dependencies that decide whether an update may run.
 *
 * @since 1.9.0
 */
trait API_Update_Policy {

	/**
	 * Return every stored version pin.
	 *
	 * @since 1.8.0
	 * @return array Map of repository name to pin.
	 */
	public function get_pins() {
		$pins = get_option( 'plugin_hub_pins', array() );
		return is_array( $pins ) ? $pins : array();
	}

	/**
	 * Return the pin for one repository.
	 *
	 * @since 1.8.0
	 * @param string $repo Repository name.
	 * @return string Pin or an empty string.
	 */
	public function get_pin( $repo ) {
		$pins = $this->get_pins();
		return isset( $pins[ $repo ] ) && is_string( $pins[ $repo ] ) ? $pins[ $repo ] : '';
	}

	/**
	 * Store or clear the pin for one repository.
	 *
	 * @since 1.8.0
	 * @param string $repo Repository name.
	 * @param string $pin  Pin (exact version, `1.x`, `1.2.x`) or an empty string to unpin.
	 * @return bool|\WP_Error
	 */
	public function set_pin( $repo, $pin ) {
		$pin = trim( (string) $pin );

		if ( ! $this->is_valid_repo_name( $repo ) || ! Policy::is_valid_pin( $pin ) ) {
			return new \WP_Error( 'plugin_hub_invalid_pin', __( 'Invalid version pin.', 'plugin-hub' ) );
		}

		$pins = $this->get_pins();
		if ( '' === $pin ) {
			unset( $pins[ $repo ] );
		} else {
			$pins[ $repo ] = $pin;
		}

		update_option( 'plugin_hub_pins', $pins, false );
		$this->log_activity( 'pin', $repo, $pin );

		return true;
	}

	/**
	 * Versions that were automatically rolled back and must not be retried.
	 *
	 * @since 1.8.0
	 * @return array Map of repository name to list of versions.
	 */
	public function get_failed_versions() {
		$failed = get_option( 'plugin_hub_failed_versions', array() );
		return is_array( $failed ) ? $failed : array();
	}

	/**
	 * Remember a release that failed its health check.
	 *
	 * @since 1.8.0
	 * @param string $repo    Repository name.
	 * @param string $version Failed version.
	 */
	private function record_failed_version( $repo, $version ) {
		$failed          = $this->get_failed_versions();
		$failed[ $repo ] = array_values( array_unique( array_merge( (array) ( $failed[ $repo ] ?? array() ), array( $version ) ) ) );
		update_option( 'plugin_hub_failed_versions', $failed, false );
	}

	/**
	 * Whether a visible and installable update exists for a catalog entry.
	 *
	 * Takes version pins and releases that previously failed their health
	 * check into account, unlike is_update_available().
	 *
	 * @since 1.8.0
	 * @param array  $repo              Repository data.
	 * @param string $installed_version Installed version.
	 * @return bool
	 */
	public function is_update_allowed( $repo, $installed_version ) {
		return $this->is_update_available( $repo, $installed_version ) && '' === $this->get_update_block_reason( $repo, $installed_version );
	}

	/**
	 * Why an available update is not offered, or '' when it is.
	 *
	 * @since 1.9.0
	 * @param array  $repo              Repository data.
	 * @param string $installed_version Installed version.
	 * @return string Translated reason.
	 */
	public function get_update_block_reason( $repo, $installed_version ) {
		if ( ! $this->is_update_available( $repo, $installed_version ) ) {
			return '';
		}

		$pin = $this->get_pin( $repo['name'] );
		if ( ! Policy::pin_allows( $pin, $repo['version'] ) ) {
			/* translators: 1: New version number, 2: Version pin. */
			return sprintf( __( 'Update to %1$s is blocked by the pin %2$s.', 'plugin-hub' ), $repo['version'], $pin );
		}

		if ( null !== $this->get_withdrawn_reason( $repo, $repo['version'] ) ) {
			/* translators: %s: Version number. */
			return sprintf( __( 'Version %s was withdrawn from the catalog.', 'plugin-hub' ), $repo['version'] );
		}

		$issues = $this->get_compatibility_issues( $repo );
		if ( $issues ) {
			/* translators: 1: New version number, 2: Requirements this site does not meet. */
			return sprintf( __( 'Update to %1$s is not compatible with this site: %2$s', 'plugin-hub' ), $repo['version'], implode( ' ', $issues ) );
		}

		$failed = $this->get_failed_versions();
		if ( in_array( $repo['version'], (array) ( $failed[ $repo['name'] ] ?? array() ), true ) ) {
			/* translators: %s: New version number. */
			return sprintf( __( 'Update to %s failed its health check earlier and is not offered again.', 'plugin-hub' ), $repo['version'] );
		}

		return '';
	}

	/**
	 * WordPress and PHP versions of this site.
	 *
	 * @since  1.9.0
	 * @return array{wp: string, php: string}
	 */
	protected function get_site_versions() {
		$wp = function_exists( 'wp_get_wp_version' ) ? wp_get_wp_version() : (string) get_bloginfo( 'version' );
		return array(
			'wp'  => (string) preg_replace( '/-.*$/', '', (string) $wp ),
			'php' => PHP_VERSION,
		);
	}

	/**
	 * Requirements of the catalog version this site does not meet.
	 *
	 * Uses the `requires` and `requires_php` the catalog publishes for the
	 * current release, so an install or update that would break the site is
	 * refused before anything is downloaded.
	 *
	 * @since 1.9.0
	 * @param array $repo Catalog repository.
	 * @return string[] Translated messages; empty when compatible.
	 */
	public function get_compatibility_issues( $repo ) {
		$requirements = $this->get_requirements( $repo );
		$site         = $this->get_site_versions();
		$issues       = array();

		if ( '' !== $requirements['requires'] && version_compare( $site['wp'], $requirements['requires'], '<' ) ) {
			/* translators: 1: Required WordPress version, 2: Installed WordPress version. */
			$issues[] = sprintf( __( 'It requires WordPress %1$s; this site runs %2$s.', 'plugin-hub' ), $requirements['requires'], $site['wp'] );
		}
		if ( '' !== $requirements['requires_php'] && version_compare( $site['php'], $requirements['requires_php'], '<' ) ) {
			/* translators: 1: Required PHP version, 2: Installed PHP version. */
			$issues[] = sprintf( __( 'It requires PHP %1$s; this site runs %2$s.', 'plugin-hub' ), $requirements['requires_php'], $site['php'] );
		}

		return $issues;
	}

	/**
	 * Why a release was withdrawn from the catalog.
	 *
	 * @since 1.9.0
	 * @param array  $repo    Catalog repository.
	 * @param string $version Version.
	 * @return string|null The reason ('' when none was given), or null when the release is not withdrawn.
	 */
	public function get_withdrawn_reason( $repo, $version ) {
		$version = self::full_version( $version );
		foreach ( (array) ( $repo['yanked'] ?? array() ) as $yanked => $reason ) {
			if ( 0 === version_compare( self::full_version( $yanked ), $version ) ) {
				return (string) $reason;
			}
		}
		return null;
	}

	/**
	 * A version with a patch number ("1.1" → "1.1.0") and without a "v" prefix,
	 * so version_compare() treats both spellings as equal.
	 *
	 * @since  1.9.0
	 * @param  string|int $version Version.
	 * @return string
	 */
	private static function full_version( $version ) {
		$version = ltrim( trim( (string) $version ), 'vV' );
		return preg_match( '/^\d+\.\d+$/D', $version ) ? $version . '.0' : $version;
	}

	/**
	 * Catalog warnings about installed plugins: withdrawn versions and plugins
	 * that are no longer maintained.
	 *
	 * Uses cached catalog data only.
	 *
	 * @since 1.9.0
	 * @return array List of arrays: repo, name, version, type (withdrawn|abandoned), message.
	 */
	public function get_catalog_warnings() {
		$warnings = array();

		foreach ( $this->get_cached_repos() as $repo ) {
			if ( empty( $repo['name'] ) || ! $this->is_plugin_installed( $repo['name'] ) ) {
				continue;
			}

			$name    = '' !== (string) ( $repo['display_name'] ?? '' ) ? $repo['display_name'] : $repo['name'];
			$version = $this->get_installed_plugin_version( $repo['name'] );
			$reason  = $this->get_withdrawn_reason( $repo, $version );

			if ( null !== $reason ) {
				if ( $this->is_update_allowed( $repo, $version ) ) {
					/* translators: %s: Version number. */
					$advice = sprintf( __( 'Update to %s.', 'plugin-hub' ), $repo['version'] );
				} else {
					$advice = __( 'Roll back to an earlier version or deactivate the plugin.', 'plugin-hub' );
				}
				$warnings[] = array(
					'repo'    => $repo['name'],
					'name'    => $name,
					'version' => $version,
					'type'    => 'withdrawn',
					'message' => trim(
						sprintf(
							/* translators: 1: Plugin name, 2: Version number. */
							__( '%1$s %2$s was withdrawn by its developers.', 'plugin-hub' ),
							$name,
							$version
						) . ( '' !== $reason ? ' ' . $reason : '' ) . ' ' . $advice
					),
				);
			}

			if ( isset( $repo['abandoned'] ) && false !== $repo['abandoned'] ) {
				/* translators: %s: Plugin name. */
				$message = sprintf( __( '%s is no longer maintained.', 'plugin-hub' ), $name );
				if ( '' !== (string) $repo['abandoned'] ) {
					$message .= ' ' . $repo['abandoned'];
				}
				if ( ! empty( $repo['replaced_by'] ) ) {
					/* translators: %s: Repository name of the replacement plugin. */
					$message .= ' ' . sprintf( __( 'Its replacement is %s.', 'plugin-hub' ), $repo['replaced_by'] );
				}
				$warnings[] = array(
					'repo'    => $repo['name'],
					'name'    => $name,
					'version' => $version,
					'type'    => 'abandoned',
					'message' => $message,
				);
			}
		}

		return $warnings;
	}

	/**
	 * Installed plugins that declare a dependency on a catalog plugin.
	 *
	 * @since 1.8.0
	 * @param string $repo Repository name (plugin slug).
	 * @return array List of arrays with file, name and active.
	 */
	public function get_dependents( $repo ) {
		$plugins = $this->get_all_installed_plugins();
		$result  = array();

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( Policy::dependents_of( $repo, $plugins ) as $file ) {
			$result[] = array(
				'file'   => $file,
				'name'   => (string) ( $plugins[ $file ]['Name'] ?? $file ),
				'active' => is_plugin_active( $file ) || ( is_multisite() && is_plugin_active_for_network( $file ) ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
			);
		}

		return $result;
	}

	/**
	 * Required plugins ("Requires Plugins" header) that are not installed.
	 *
	 * @since 1.8.0
	 * @param string $repo Repository name.
	 * @return array Missing slugs.
	 */
	public function get_missing_requirements( $repo ) {
		$file = $this->get_plugin_file( $repo );
		if ( ! $file ) {
			return array();
		}

		$plugins = $this->get_all_installed_plugins();
		return Policy::missing_requirements( (array) ( $plugins[ $file ] ?? array() ), $this->get_installed_slugs() );
	}

	/**
	 * Names of active plugins that require the given plugin.
	 *
	 * @since  1.8.0
	 * @access private
	 * @param  string $repo_name Repository name.
	 * @return string[]
	 */
	private function get_active_dependent_names( $repo_name ) {
		$names = array();
		foreach ( $this->get_dependents( $repo_name ) as $dependent ) {
			if ( $dependent['active'] ) {
				$names[] = $dependent['name'];
			}
		}
		return $names;
	}
}
