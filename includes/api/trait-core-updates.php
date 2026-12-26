<?php
/**
 * Guards for updates WordPress starts itself (Plugins screen, Dashboard > Updates, background updates).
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
 * Guards for updates WordPress starts itself (Plugins screen, Dashboard > Updates, background updates).
 *
 * @since 1.9.0
 */
trait API_Core_Updates {

	/**
	 * Whether an update_plugins entry was added by Plugin Hub.
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  mixed $item Update entry.
	 * @return bool
	 */
	private function is_hub_update_item( $item ) {
		return is_object( $item ) && isset( $item->id ) && is_string( $item->id ) && 0 === strpos( $item->id, 'https://github.com/' . PLUGIN_HUB_ORGANIZATION . '/' );
	}

	/**
	 * Catalog repository a plugin basename belongs to.
	 *
	 * Uses only cached catalog data: these hooks run inside other requests.
	 *
	 * @since  1.9.0
	 * @param  string $plugin_file Plugin basename.
	 * @return array|null
	 */
	public function get_catalog_repo_for_file( $plugin_file ) {
		$slug = dirname( (string) $plugin_file );
		if ( '.' === $slug || '' === $slug ) {
			return null;
		}

		foreach ( $this->get_cached_repos() as $repo ) {
			if ( isset( $repo['name'] ) && 0 === strcasecmp( $repo['name'], $slug ) ) {
				return $repo;
			}
		}

		return null;
	}

	/**
	 * Keep WordPress' background updater away from catalog plugins.
	 *
	 * Core auto-updates would skip Plugin Hub's backups, health check, release
	 * delay, maintenance window and failed-release list. Plugin Hub runs those
	 * updates itself for the plugins that have auto-update on in Plugin Hub.
	 *
	 * @since 1.9.0
	 * @param bool|null $update Whether to update.
	 * @param object    $item   Update offer.
	 * @return bool|null
	 */
	public function filter_core_auto_update( $update, $item ) {
		if ( $this->is_hub_update_item( $item ) ) {
			return false;
		}

		if ( is_object( $item ) && isset( $item->plugin ) && $this->get_catalog_repo_for_file( (string) $item->plugin ) ) {
			return false;
		}

		return $update;
	}

	/**
	 * Replace the core auto-update toggle of catalog plugins on the Plugins screen.
	 *
	 * @since 1.9.0
	 * @param string $html        Toggle markup.
	 * @param string $plugin_file Plugin basename.
	 * @return string
	 */
	public function filter_auto_update_setting_html( $html, $plugin_file ) {
		$repo = $this->get_catalog_repo_for_file( $plugin_file );
		if ( ! $repo ) {
			return $html;
		}

		$enabled = in_array( $repo['name'], (array) get_option( 'plugin_hub_autoupdate_plugins', array() ), true );
		$label   = $enabled ? __( 'Auto-updates on in Plugin Hub', 'plugin-hub' ) : __( 'Auto-updates off in Plugin Hub', 'plugin-hub' );

		return '<a class="plugin-hub-managed-autoupdate" href="' . esc_url( page_url( array( 's' => $repo['name'] ) ) ) . '">' . esc_html( $label ) . '</a>';
	}

	/**
	 * Verify the package of a catalog plugin updated from a core screen.
	 *
	 * @since 1.9.0
	 * @param bool|\WP_Error|string $reply      Existing reply.
	 * @param string                $package    Package URL.
	 * @param \WP_Upgrader|null     $upgrader   Upgrader instance (unused).
	 * @param array                 $hook_extra Upgrader context.
	 * @return bool|\WP_Error|string
	 */
	public function verify_core_package( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		unset( $upgrader );

		if ( $this->own_operation || false !== $reply || empty( $hook_extra['plugin'] ) || ! is_string( $package ) ) {
			return $reply;
		}

		$plugin_file = (string) $hook_extra['plugin'];
		$updates     = get_site_transient( 'update_plugins' );
		$item        = is_object( $updates ) && isset( $updates->response[ $plugin_file ] ) ? $updates->response[ $plugin_file ] : null;
		$repo        = $this->get_catalog_repo_for_file( $plugin_file );

		if ( ! $repo || ! $this->is_hub_update_item( $item ) || ! isset( $item->package, $item->new_version ) || $item->package !== $package ) {
			return $reply;
		}

		$expected = $this->get_expected_checksum( $repo, (string) $item->new_version, $package );
		if ( '' === $expected && Settings::get( 'require_checksum' ) ) {
			return new \WP_Error( 'plugin_hub_no_checksum', __( 'This release has no published SHA-256 checksum, and checksum verification is required in the Plugin Hub settings.', 'plugin-hub' ) );
		}

		if ( '' !== $expected || Settings::get( 'require_attestation' ) ) {
			return $this->download_and_verify( $package, $expected, $repo['name'] );
		}

		return $reply;
	}

	/**
	 * Back up a catalog plugin before a core screen replaces it.
	 *
	 * @since 1.9.0
	 * @param bool|\WP_Error $response   Installation response.
	 * @param array          $hook_extra Upgrader context.
	 * @return bool|\WP_Error
	 */
	public function backup_before_core_update( $response, $hook_extra ) {
		if ( $this->own_operation || is_wp_error( $response ) || empty( $hook_extra['plugin'] ) ) {
			return $response;
		}

		$plugin_file = (string) $hook_extra['plugin'];
		$repo        = $this->get_catalog_repo_for_file( $plugin_file );
		if ( $repo && is_dir( WP_PLUGIN_DIR . '/' . dirname( $plugin_file ) ) ) {
			$backup = Backups::create( $repo['name'], $plugin_file );
			if ( is_wp_error( $backup ) ) {
				$this->log( 'Backup before a core update failed for ' . $repo['name'] . ': ' . $backup->get_error_message() );
			}
		}

		return $response;
	}

	/**
	 * Record catalog plugin updates made from core screens in the activity log.
	 *
	 * @since 1.9.0
	 * @param \WP_Upgrader $upgrader   Upgrader (unused).
	 * @param array        $hook_extra Upgrader context.
	 */
	public function log_core_update( $upgrader, $hook_extra ) {
		unset( $upgrader );

		if ( $this->own_operation || ! is_array( $hook_extra ) || 'plugin' !== ( $hook_extra['type'] ?? '' ) || 'update' !== ( $hook_extra['action'] ?? '' ) ) {
			return;
		}

		$files = isset( $hook_extra['plugins'] ) ? (array) $hook_extra['plugins'] : ( isset( $hook_extra['plugin'] ) ? array( $hook_extra['plugin'] ) : array() );
		$this->forget_installed_plugins();

		foreach ( $files as $plugin_file ) {
			$repo = $this->get_catalog_repo_for_file( (string) $plugin_file );
			if ( $repo ) {
				$this->log_activity( 'update', $repo['name'], $this->get_installed_plugin_version( $repo['name'] ) );
			}
		}
	}
}
