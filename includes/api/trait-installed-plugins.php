<?php
/**
 * Lookups of installed plugins (one index per request).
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
 * Lookups of installed plugins (one index per request).
 *
 * @since 1.9.0
 */
trait API_Installed_Plugins {

	/**
	 * Get all installed plugins, caching the result for the current request.
	 *
	 * Calling get_plugins() is expensive (reads disk). In a single admin page
	 * load the installed plugin list doesn't change, so we cache it to avoid
	 * calling it dozens of times in the plugin list loop.
	 *
	 * @since  1.3.0
	 * @access private
	 * @return array All installed plugins from get_plugins().
	 */
	private function get_all_installed_plugins() {
		if ( null === $this->installed_plugins_cache ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$this->installed_plugins_cache = get_plugins();
			$this->plugin_files_by_slug    = null;
		}
		return $this->installed_plugins_cache;
	}

	/**
	 * Map of plugin directory slug to the first plugin file in that directory.
	 *
	 * Matches the order of get_plugins(), so the result is the same as scanning
	 * the list for the first file under `{slug}/`.
	 *
	 * @since  1.9.0
	 * @access private
	 * @return array
	 */
	private function get_plugin_files_by_slug() {
		$plugins = $this->get_all_installed_plugins();

		if ( null === $this->plugin_files_by_slug ) {
			$map = array();
			foreach ( array_keys( $plugins ) as $plugin_file ) {
				$plugin_file = (string) $plugin_file;
				$slash       = strpos( $plugin_file, '/' );
				if ( false === $slash ) {
					continue;
				}
				$slug = substr( $plugin_file, 0, $slash );
				if ( ! isset( $map[ $slug ] ) ) {
					$map[ $slug ] = $plugin_file;
				}
			}
			$this->plugin_files_by_slug = $map;
		}

		return $this->plugin_files_by_slug;
	}

	/**
	 * Forget the in-request plugin list after files on disk changed.
	 *
	 * @since  1.9.0
	 * @access private
	 */
	private function forget_installed_plugins() {
		$this->installed_plugins_cache = null;
		$this->plugin_files_by_slug    = null;
	}

	/**
	 * Check if a plugin is installed.
	 *
	 * @since  1.0.0
	 * @param  string $plugin_name The plugin name/slug.
	 * @return bool                True if installed, false otherwise.
	 */
	public function is_plugin_installed( $plugin_name ) {
		return false !== $this->get_plugin_file( $plugin_name );
	}

	/**
	 * Check if a plugin is active.
	 *
	 * @since  1.0.0
	 * @param  string $plugin_name The plugin name/slug.
	 * @return bool                True if active, false otherwise.
	 */
	public function is_plugin_active( $plugin_name ) {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugin_file = $this->get_plugin_file( $plugin_name );
		$is_active   = $plugin_file && is_plugin_active( $plugin_file ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals

		if ( ! $is_active && is_multisite() && $plugin_file ) {
			$is_active = is_plugin_active_for_network( $plugin_file );
		}

		return $is_active;
	}

	/**
	 * Get the plugin file path.
	 *
	 * @since  1.0.0
	 * @param  string $plugin_name The plugin name/slug.
	 * @return string|bool              Plugin file path or false if not found.
	 */
	public function get_plugin_file( $plugin_name ) {
		$map = $this->get_plugin_files_by_slug();
		return isset( $map[ $plugin_name ] ) ? $map[ $plugin_name ] : false;
	}

	/**
	 * Get the installed plugin version.
	 *
	 * @since  1.0.0
	 * @param  string $plugin_name The plugin name/slug.
	 * @return string              Version number or 'Not Installed'.
	 */
	public function get_installed_plugin_version( $plugin_name ) {
		$plugin_file = $this->get_plugin_file( $plugin_name );
		if ( ! $plugin_file ) {
			return 'Not Installed';
		}

		// get_plugins() already parsed every header; reuse it instead of reading
		// the file again. Operations that change files reset the cache first.
		$plugins = $this->get_all_installed_plugins();
		if ( isset( $plugins[ $plugin_file ]['Version'] ) ) {
			return (string) $plugins[ $plugin_file ]['Version'];
		}

		$plugin_data = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin_file, false, false );
		return (string) $plugin_data['Version'];
	}

	/**
	 * Return all installed plugins (cached for the request).
	 *
	 * @since 1.8.0
	 * @return array
	 */
	public function get_installed_plugins() {
		return $this->get_all_installed_plugins();
	}

	/**
	 * Slugs of every installed plugin.
	 *
	 * @since  1.8.0
	 * @access private
	 * @return array
	 */
	private function get_installed_slugs() {
		$slugs = array();
		foreach ( array_keys( $this->get_all_installed_plugins() ) as $file ) {
			$slugs[] = false !== strpos( $file, '/' ) ? dirname( $file ) : basename( $file, '.php' );
		}
		return $slugs;
	}
}
