<?php
/**
 * Install, activate, deactivate, update and delete catalog plugins, with their AJAX handlers.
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
 * Install, activate, deactivate, update and delete catalog plugins, with their AJAX handlers.
 *
 * @since 1.9.0
 */
trait API_Plugin_Operations {

	/**
	 * Load the admin includes the upgrader needs.
	 *
	 * @since  1.8.0
	 * @access private
	 */
	private function load_upgrader() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
	}

	/**
	 * Install a catalog plugin.
	 *
	 * @since 1.8.0
	 * @param string $repo_name  Repository name.
	 * @param string $version    Catalog version to install.
	 * @param bool   $background Use a silent upgrader skin (cron, CLI).
	 * @return true|\WP_Error
	 */
	public function install_plugin( $repo_name, $version, $background = false ) {
		if ( empty( $repo_name ) || empty( $version ) || ! $this->is_valid_repo_name( $repo_name ) || ! $this->is_valid_version( $version ) ) {
			return new \WP_Error( 'plugin_hub_invalid', esc_html__( 'Invalid plugin information.', 'plugin-hub' ) );
		}

		$repo = $this->get_catalog_repository( $repo_name );
		if ( ! $repo || 0 !== version_compare( $repo['version'], $version ) ) {
			return new \WP_Error( 'plugin_hub_untrusted', esc_html__( 'The requested plugin version is not in the trusted catalog.', 'plugin-hub' ) );
		}

		if ( $this->is_plugin_installed( $repo_name ) ) {
			return new \WP_Error( 'plugin_hub_installed', esc_html__( 'The plugin is already installed.', 'plugin-hub' ) );
		}

		$refused = $this->refuse_release( $repo, $version, true );
		if ( $refused ) {
			return $refused;
		}

		$download_url = $this->get_github_release_download_url( $repo_name, $version );

		if ( ! $download_url ) {
			/* translators: %1$s: Repository name, %2$s: Version number */
			return new \WP_Error( 'plugin_hub_no_package', sprintf( esc_html__( 'Unable to fetch download URL for %1$s v%2$s. Please check the error log for more details.', 'plugin-hub' ), $repo_name, $version ) );
		}

		if ( ! $this->is_github_url( $download_url ) ) {
			return new \WP_Error( 'plugin_hub_bad_url', esc_html__( 'Invalid download URL.', 'plugin-hub' ) );
		}

		$verification = $this->begin_package_verification( $repo, $version, $download_url );
		if ( is_wp_error( $verification ) ) {
			return $verification;
		}

		$this->load_upgrader();

		$skin                        = $background ? new \Automatic_Upgrader_Skin() : new \WP_Ajax_Upgrader_Skin();
		$upgrader                    = new \Plugin_Upgrader( $skin );
		$this->expected_package_slug = $repo_name;
		add_filter( 'upgrader_source_selection', array( $this, 'normalize_package_source' ), 10, 4 );
		$this->own_operation = true;
		$installed           = $this->upgrader_outcome( $upgrader->install( $download_url ), $skin );
		$this->own_operation = false;
		remove_filter( 'upgrader_source_selection', array( $this, 'normalize_package_source' ), 10 );
		$this->expected_package_slug = '';
		$this->end_package_verification();

		if ( is_wp_error( $installed ) ) {
			return $installed;
		} elseif ( false === $installed ) {
			return new \WP_Error( 'plugin_hub_install_failed', esc_html__( 'Installation failed. Please check the error log for more details.', 'plugin-hub' ) );
		}

		$plugin_info = $upgrader->plugin_info();
		if ( ! $plugin_info ) {
			return new \WP_Error( 'plugin_hub_no_file', esc_html__( 'Plugin installed but file path could not be determined.', 'plugin-hub' ) );
		}

		wp_clean_plugins_cache();
		$this->forget_installed_plugins();
		$installed_version = $this->get_installed_plugin_version( $repo_name );
		if ( 0 !== version_compare( $installed_version, $version ) ) {
			return new \WP_Error( 'plugin_hub_unverified', esc_html__( 'Plugin installation completed but the installed version could not be verified.', 'plugin-hub' ) );
		}

		$this->load_github_plugins();
		$this->github_plugins[ $repo_name ] = array(
			'repo' => $repo_name,
			'file' => $plugin_info,
		);
		update_option( 'plugin_hub_github_plugins', $this->github_plugins, false );
		$this->log_activity( 'install', $repo_name, $version );

		return true;
	}

	/**
	 * Refuse a withdrawn release, or the current release when this site does
	 * not meet its requirements.
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  array  $repo               Catalog repository.
	 * @param  string $version            Version to install.
	 * @param  bool   $check_requirements Check the catalog requirements (they describe the current release only).
	 * @return \WP_Error|null
	 */
	private function refuse_release( $repo, $version, $check_requirements ) {
		$reason = $this->get_withdrawn_reason( $repo, $version );
		if ( null !== $reason ) {
			/* translators: %s: Version number. */
			$message = sprintf( __( 'Version %s was withdrawn from the catalog and cannot be installed.', 'plugin-hub' ), $version );
			return new \WP_Error( 'plugin_hub_withdrawn', esc_html( trim( $message . ' ' . $reason ) ) );
		}

		if ( $check_requirements ) {
			$issues = $this->get_compatibility_issues( $repo );
			if ( $issues ) {
				/* translators: %s: Requirements this site does not meet. */
				return new \WP_Error( 'plugin_hub_incompatible', esc_html( sprintf( __( 'This version is not compatible with this site. %s', 'plugin-hub' ), implode( ' ', $issues ) ) ) );
			}
		}

		return null;
	}

	/**
	 * AJAX handler for installing a GitHub plugin.
	 *
	 * @since 1.0.0
	 */
	public function ajax_install_github_plugin() {
		check_ajax_referer( 'plugin-hub-nonce', 'nonce' );

		if ( ! current_user_can( 'install_plugins' ) ) {
			wp_send_json_error( esc_html__( 'You do not have permission to install plugins.', 'plugin-hub' ) );
		}

		$repo_name = isset( $_POST['repo'] ) ? sanitize_text_field( wp_unslash( $_POST['repo'] ) ) : '';
		$version   = isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';

		$job    = $this->claim_queued_job();
		$result = $this->install_plugin( $repo_name, $version );
		Job_Queue::finish( $job );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( esc_html__( 'Plugin installed successfully.', 'plugin-hub' ) );
	}

	/**
	 * Claim the queued bulk job an AJAX request runs, if it names one.
	 *
	 * Ends the request when the background run already handles the job.
	 *
	 * @since  1.9.0
	 * @access private
	 * @return string Job ID, or '' when the request is not part of a queued bulk action.
	 */
	private function claim_queued_job() {
		$job = isset( $_POST['queue_job'] ) ? sanitize_key( wp_unslash( $_POST['queue_job'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Callers verified the nonce.
		if ( ! Job_Queue::claim( $job ) ) {
			wp_send_json_error( esc_html__( 'This operation is already running in the background.', 'plugin-hub' ) );
		}
		return $job;
	}

	/**
	 * Normalize GitHub zipball directories to the repository slug.
	 *
	 * GitHub-generated archives use a commit-specific root directory. WordPress
	 * requires a stable plugin directory so future updates can find the plugin.
	 *
	 * @since 1.4.0
	 * @param string       $source        Extracted source path.
	 * @param string       $remote_source Temporary extraction parent path.
	 * @param \WP_Upgrader $upgrader      Upgrader instance.
	 * @param array        $hook_extra    Upgrader context.
	 * @return string|\WP_Error
	 */
	public function normalize_package_source( $source, $remote_source, $upgrader, $hook_extra ) {
		unset( $upgrader, $hook_extra );

		if ( empty( $this->expected_package_slug ) ) {
			return $source;
		}

		$desired_source = trailingslashit( $remote_source ) . $this->expected_package_slug . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $desired_source ) ) {
			return $source;
		}

		global $wp_filesystem;
		if ( ! $wp_filesystem || ! $wp_filesystem->move( $source, $desired_source, true ) ) {
			return new \WP_Error( 'plugin_hub_source_rename_failed', __( 'The downloaded plugin package could not be prepared.', 'plugin-hub' ) );
		}

		return $desired_source;
	}

	/**
	 * Whether a request needs the network-wide variant of an action.
	 *
	 * @since  1.8.0
	 * @access private
	 * @return bool
	 */
	private function requested_network() {
		$network = isset( $_POST['network'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['network'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the calling AJAX handler.

		if ( $network && ( ! is_multisite() || ! current_user_can( 'manage_network_plugins' ) ) ) {
			wp_send_json_error( esc_html__( 'You do not have permission to manage network plugins.', 'plugin-hub' ) );
		}

		return $network;
	}

	/**
	 * Whether the request carries the "force" confirmation flag.
	 *
	 * @since  1.8.0
	 * @access private
	 * @return bool
	 */
	private function requested_force() {
		return isset( $_POST['force'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['force'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the calling AJAX handler.
	}

	/**
	 * Activate a catalog plugin.
	 *
	 * @since 1.8.0
	 * @param string $repo_name Repository name.
	 * @param bool   $network   Activate for the whole network.
	 * @return true|\WP_Error
	 */
	public function activate_plugin_by_repo( $repo_name, $network = false ) {
		if ( empty( $repo_name ) || ! $this->is_valid_repo_name( $repo_name ) ) {
			return new \WP_Error( 'plugin_hub_invalid', esc_html__( 'Invalid plugin information.', 'plugin-hub' ) );
		}

		$plugin_file = $this->get_plugin_file( $repo_name );
		if ( ! $plugin_file ) {
			return new \WP_Error( 'plugin_hub_not_found', esc_html__( 'Plugin not found.', 'plugin-hub' ) );
		}

		$this->load_upgrader();
		$result = activate_plugin( $plugin_file, '', (bool) $network );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		delete_option( "plugin_hub_disabled_{$repo_name}" );
		$this->log_activity( 'activate', $repo_name, $this->get_installed_plugin_version( $repo_name ) );

		return true;
	}

	/**
	 * AJAX handler for activating a GitHub plugin.
	 *
	 * @since 1.0.0
	 */
	public function ajax_activate_github_plugin() {
		check_ajax_referer( 'plugin-hub-nonce', 'nonce' );

		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( esc_html__( 'You do not have permission to activate plugins.', 'plugin-hub' ) );
		}

		$repo_name = isset( $_POST['repo'] ) ? sanitize_text_field( wp_unslash( $_POST['repo'] ) ) : '';
		$result    = $this->activate_plugin_by_repo( $repo_name, $this->requested_network() );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( esc_html__( 'Plugin activated successfully.', 'plugin-hub' ) );
	}

	/**
	 * Deactivate a catalog plugin.
	 *
	 * @since 1.8.0
	 * @param string $repo_name Repository name.
	 * @param bool   $network   Deactivate for the whole network.
	 * @param bool   $force     Skip the dependent plugin check.
	 * @return true|\WP_Error
	 */
	public function deactivate_plugin_by_repo( $repo_name, $network = false, $force = false ) {
		if ( empty( $repo_name ) || ! $this->is_valid_repo_name( $repo_name ) ) {
			return new \WP_Error( 'plugin_hub_invalid', esc_html__( 'Invalid plugin information.', 'plugin-hub' ) );
		}

		$plugin_file = $this->get_plugin_file( $repo_name );
		if ( ! $plugin_file ) {
			return new \WP_Error( 'plugin_hub_not_found', esc_html__( 'Plugin not found.', 'plugin-hub' ) );
		}

		$this->load_upgrader();

		if ( is_multisite() && ! $network && is_plugin_active_for_network( $plugin_file ) ) {
			return new \WP_Error( 'plugin_hub_network_active', esc_html__( 'Network-active plugins must be managed from Network Admin.', 'plugin-hub' ) );
		}

		if ( ! $force ) {
			$dependents = $this->get_active_dependent_names( $repo_name );
			if ( ! empty( $dependents ) ) {
				/* translators: %s: Comma-separated plugin names. */
				return new \WP_Error( 'plugin_hub_has_dependents', sprintf( esc_html__( 'These active plugins require this plugin: %s', 'plugin-hub' ), implode( ', ', $dependents ) ) );
			}
		}

		$deactivated_version = $this->get_installed_plugin_version( $repo_name );
		deactivate_plugins( $plugin_file, false, (bool) $network );
		$this->log_activity( 'deactivate', $repo_name, $deactivated_version );

		return true;
	}

	/**
	 * AJAX handler for deactivating a GitHub plugin.
	 *
	 * @since 1.0.0
	 */
	public function ajax_deactivate_github_plugin() {
		check_ajax_referer( 'plugin-hub-nonce', 'nonce' );

		if ( ! current_user_can( 'deactivate_plugins' ) ) {
			wp_send_json_error( esc_html__( 'You do not have permission to deactivate plugins.', 'plugin-hub' ) );
		}

		$repo_name = isset( $_POST['repo'] ) ? sanitize_text_field( wp_unslash( $_POST['repo'] ) ) : '';
		$result    = $this->deactivate_plugin_by_repo( $repo_name, $this->requested_network(), $this->requested_force() );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( esc_html__( 'Plugin deactivated successfully.', 'plugin-hub' ) );
	}

	/**
	 * Update (or roll back) a catalog plugin.
	 *
	 * Creates a local backup first, verifies the result and, for updates of an
	 * active plugin, runs a loopback health check and automatically restores
	 * the previous version when the site breaks.
	 *
	 * @since 1.8.0
	 * @param string $repo_name   Repository name.
	 * @param string $version     Target version.
	 * @param bool   $is_rollback Installing an older release on purpose.
	 * @param bool   $background  Use a silent upgrader skin (cron, CLI).
	 * @param string $log_action  Activity log action; defaults to update/rollback.
	 * @return true|\WP_Error
	 */
	public function update_plugin( $repo_name, $version, $is_rollback = false, $background = false, $log_action = '' ) {
		if ( empty( $repo_name ) || empty( $version ) || ! $this->is_valid_repo_name( $repo_name ) || ! $this->is_valid_version( $version ) ) {
			return new \WP_Error( 'plugin_hub_invalid', esc_html__( 'Invalid plugin information.', 'plugin-hub' ) );
		}

		$repo = $this->get_catalog_repository( $repo_name );
		if ( ! $repo ) {
			return new \WP_Error( 'plugin_hub_untrusted', esc_html__( 'The requested plugin is not in the trusted catalog.', 'plugin-hub' ) );
		}

		if ( ! $is_rollback && 0 !== version_compare( $repo['version'], $version ) ) {
			return new \WP_Error( 'plugin_hub_stale', esc_html__( 'The requested update is no longer current. Refresh the plugin list and try again.', 'plugin-hub' ) );
		}

		$current_version = $this->get_installed_plugin_version( $repo_name );
		if ( 'Not Installed' === $current_version ) {
			return new \WP_Error( 'plugin_hub_not_found', esc_html__( 'Plugin not found.', 'plugin-hub' ) );
		}
		if ( ! $is_rollback && version_compare( $version, $current_version, '<=' ) ) {
			return new \WP_Error( 'plugin_hub_current', esc_html__( 'The installed plugin is already at this version or newer.', 'plugin-hub' ) );
		}
		if ( $is_rollback && 0 === version_compare( $version, $current_version ) ) {
			return new \WP_Error( 'plugin_hub_current', esc_html__( 'The selected version is already installed.', 'plugin-hub' ) );
		}
		if ( $is_rollback && version_compare( $version, $current_version, '>' ) ) {
			return new \WP_Error( 'plugin_hub_not_older', esc_html__( 'Rollback only supports installing an older version. Use Update instead.', 'plugin-hub' ) );
		}

		$refused = $this->refuse_release( $repo, $version, ! $is_rollback );
		if ( $refused ) {
			return $refused;
		}

		if ( ! $is_rollback && ! Policy::pin_allows( $this->get_pin( $repo_name ), $version ) ) {
			/* translators: %s: Version pin. */
			return new \WP_Error( 'plugin_hub_pinned', sprintf( esc_html__( 'This plugin is pinned to %s. Remove the pin to update.', 'plugin-hub' ), $this->get_pin( $repo_name ) ) );
		}

		$plugin_file        = $this->get_plugin_file( $repo_name );
		$was_active         = $this->is_plugin_active( $repo_name );
		$was_network_active = $was_active && $plugin_file && is_multisite() && is_plugin_active_for_network( $plugin_file );

		$backup_id = false;
		if ( $plugin_file ) {
			$backup_id = Backups::create( $repo_name, $plugin_file );
			if ( is_wp_error( $backup_id ) ) {
				$this->log( 'Backup before update failed for ' . $repo_name . ': ' . $backup_id->get_error_message() );
				$backup_id = false;
			}
		}

		$result = $this->perform_plugin_upgrade( $repo, $version, $background );

		if ( is_wp_error( $result ) ) {
			$this->log( 'Update failed for ' . $repo_name . '. Error: ' . $result->get_error_message() );
			return $result;
		} elseif ( false === $result ) {
			$this->log( 'Update failed for ' . $repo_name . '. No error message provided.' );
			return new \WP_Error( 'plugin_hub_update_failed', esc_html__( 'Update failed. Please check the error log for more details.', 'plugin-hub' ) );
		}

		$new_version = $this->get_installed_plugin_version( $repo_name );
		if ( 0 !== version_compare( $new_version, $version ) ) {
			$this->log( 'Update reported success but version mismatch for ' . $repo_name . '. Expected: ' . $version . ', Actual: ' . $new_version );
			return new \WP_Error( 'plugin_hub_mismatch', esc_html__( 'Update reported success but version mismatch. Please check the error log for more details.', 'plugin-hub' ) );
		}

		// Plugin_Upgrader::upgrade() deactivates an active plugin and leaves the
		// reactivation to a follow-up browser request that never happens here.
		// Reactivate it before the health check so the check sees the new code.
		$reactivated = $was_active ? $this->reactivate_plugin( $repo_name, $was_network_active ) : true;

		if ( ! $is_rollback && $was_active && Settings::get( 'auto_rollback' ) && ( is_wp_error( $reactivated ) || ! $this->check_site_health() ) ) {
			$restored = $this->auto_rollback( $repo, $current_version, is_string( $backup_id ) ? $backup_id : '' );
			if ( $restored ) {
				$this->reactivate_plugin( $repo_name, $was_network_active );
			}
			$this->record_failed_version( $repo_name, $version );
			$this->log_activity( 'auto_rollback', $repo_name, $current_version );

			return new \WP_Error(
				'plugin_hub_rolled_back',
				sprintf(
					/* translators: 1: Plugin name, 2: Failed version, 3: Restored version. */
					esc_html__( 'The site failed its health check after updating %1$s to %2$s, so version %3$s was restored automatically.', 'plugin-hub' ),
					$repo_name,
					$version,
					$restored ? $current_version : __( 'the previous version (restore failed, check the site)', 'plugin-hub' )
				)
			);
		}

		if ( '' === $log_action ) {
			$log_action = $is_rollback ? 'rollback' : 'update';
		}
		$this->log_activity( $log_action, $repo_name, $new_version );

		if ( is_wp_error( $reactivated ) ) {
			$this->log( 'Reactivation after update failed for ' . $repo_name . ': ' . $reactivated->get_error_message() );
			return new \WP_Error(
				'plugin_hub_reactivation_failed',
				sprintf(
					/* translators: 1: Version number, 2: Error message. */
					esc_html__( 'Version %1$s was installed, but the plugin could not be activated again: %2$s', 'plugin-hub' ),
					$new_version,
					wp_strip_all_tags( $reactivated->get_error_message() )
				)
			);
		}

		return true;
	}

	/**
	 * Activate a plugin again after the upgrader switched it off.
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  string $repo_name Repository name.
	 * @param  bool   $network   Whether it was network-active.
	 * @return true|\WP_Error
	 */
	private function reactivate_plugin( $repo_name, $network ) {
		$this->forget_installed_plugins();

		$plugin_file = $this->get_plugin_file( $repo_name );
		if ( ! $plugin_file ) {
			return new \WP_Error( 'plugin_hub_not_found', __( 'Plugin not found.', 'plugin-hub' ) );
		}

		$this->load_upgrader();

		if ( $network ? is_plugin_active_for_network( $plugin_file ) : is_plugin_active( $plugin_file ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
			return true;
		}

		$result = activate_plugin( $plugin_file, '', (bool) $network );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * AJAX handler for updating a GitHub plugin.
	 *
	 * @since 1.0.0
	 */
	public function ajax_update_github_plugin() {
		check_ajax_referer( 'plugin-hub-nonce', 'nonce' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error( esc_html__( 'You do not have permission to update plugins.', 'plugin-hub' ) );
		}

		$repo_name   = isset( $_POST['repo'] ) ? sanitize_text_field( wp_unslash( $_POST['repo'] ) ) : '';
		$version     = isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';
		$is_rollback = isset( $_POST['is_rollback'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['is_rollback'] ) );

		$job    = $this->claim_queued_job();
		$result = $this->update_plugin( $repo_name, $version, $is_rollback );
		Job_Queue::finish( $job );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		/* translators: %s: Version number */
		wp_send_json_success( sprintf( esc_html__( 'Plugin updated successfully to version %s', 'plugin-hub' ), $this->get_installed_plugin_version( $repo_name ) ) );
	}

	/**
	 * Upgrade a plugin through WordPress core's update pipeline.
	 *
	 * Plugin_Upgrader::upgrade() reads its package from the update_plugins site
	 * transient. Supplying a `package` method argument is not supported by core.
	 *
	 * @since 1.4.0
	 * @param array  $repo       Validated catalog repository.
	 * @param string $version    Release version to install.
	 * @param bool   $background Whether this runs from cron or CLI.
	 * @return bool|\WP_Error
	 */
	protected function perform_plugin_upgrade( $repo, $version, $background = false ) {
		$plugin_file = $this->get_plugin_file( $repo['name'] );
		if ( ! $plugin_file ) {
			return new \WP_Error( 'plugin_hub_plugin_not_found', __( 'Plugin not found.', 'plugin-hub' ) );
		}

		$download_url = $this->get_github_release_download_url( $repo['name'], $version );
		if ( ! $download_url || ! $this->is_github_url( $download_url ) ) {
			return new \WP_Error( 'plugin_hub_package_unavailable', __( 'Unable to fetch a trusted download URL for this release.', 'plugin-hub' ) );
		}

		$verification = $this->begin_package_verification( $repo, $version, $download_url );
		if ( is_wp_error( $verification ) ) {
			return $verification;
		}

		$this->load_upgrader();

		$update_data            = $repo;
		$update_data['version'] = $version;
		$updates                = get_site_transient( 'update_plugins' );

		if ( ! is_object( $updates ) ) {
			$updates = new \stdClass();
		}
		if ( ! isset( $updates->response ) || ! is_array( $updates->response ) ) {
			$updates->response = array();
		}

		$updates->response[ $plugin_file ] = $this->build_update_data( $update_data, $plugin_file, $download_url );
		$filter_removed                    = remove_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_plugin_updates' ) );
		set_site_transient( 'update_plugins', $updates );
		if ( $filter_removed ) {
			add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_plugin_updates' ) );
		}

		$skin                        = $background ? new \Automatic_Upgrader_Skin() : new \WP_Ajax_Upgrader_Skin();
		$upgrader                    = new \Plugin_Upgrader( $skin );
		$this->expected_package_slug = $repo['name'];
		add_filter( 'upgrader_source_selection', array( $this, 'normalize_package_source' ), 10, 4 );
		$this->own_operation = true;
		$result              = $this->upgrader_outcome( $upgrader->upgrade( $plugin_file ), $skin );
		$this->own_operation = false;
		remove_filter( 'upgrader_source_selection', array( $this, 'normalize_package_source' ), 10 );
		$this->expected_package_slug = '';
		$this->end_package_verification();

		wp_clean_plugins_cache();
		delete_site_transient( 'update_plugins' );
		$this->forget_installed_plugins();

		return $result;
	}

	/**
	 * Delete a catalog plugin.
	 *
	 * @since 1.8.0
	 * @param string $repo_name Repository name.
	 * @param bool   $force     Skip the dependent plugin check.
	 * @return true|\WP_Error
	 */
	public function delete_plugin_by_repo( $repo_name, $force = false ) {
		if ( empty( $repo_name ) || ! $this->is_valid_repo_name( $repo_name ) ) {
			return new \WP_Error( 'plugin_hub_invalid', esc_html__( 'Invalid plugin information.', 'plugin-hub' ) );
		}

		$plugin_file = $this->get_plugin_file( $repo_name );
		if ( ! $plugin_file ) {
			return new \WP_Error( 'plugin_hub_not_found', esc_html__( 'Plugin not found.', 'plugin-hub' ) );
		}

		if ( $this->is_plugin_active( $repo_name ) ) {
			return new \WP_Error( 'plugin_hub_active', esc_html__( 'Please deactivate the plugin before deleting.', 'plugin-hub' ) );
		}

		if ( ! $force ) {
			$dependents = $this->get_active_dependent_names( $repo_name );
			if ( ! empty( $dependents ) ) {
				/* translators: %s: Comma-separated plugin names. */
				return new \WP_Error( 'plugin_hub_has_dependents', sprintf( esc_html__( 'These active plugins require this plugin: %s', 'plugin-hub' ), implode( ', ', $dependents ) ) );
			}
		}

		$this->load_upgrader();

		$deleted_version = $this->get_installed_plugin_version( $repo_name );
		$deleted         = delete_plugins( array( $plugin_file ) );

		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}

		if ( $deleted ) {
			$this->forget_installed_plugins();
			$this->log_activity( 'delete', $repo_name, $deleted_version );
			$this->load_github_plugins();
			unset( $this->github_plugins[ $repo_name ] );
			update_option( 'plugin_hub_github_plugins', $this->github_plugins, false );
			delete_option( "plugin_hub_disabled_{$repo_name}" );

			return true;
		}

		return new \WP_Error( 'plugin_hub_delete_failed', esc_html__( 'Failed to delete the plugin.', 'plugin-hub' ) );
	}

	/**
	 * AJAX handler for deleting a GitHub plugin.
	 *
	 * @since 1.0.0
	 */
	public function ajax_delete_github_plugin() {
		check_ajax_referer( 'plugin-hub-nonce', 'nonce' );

		if ( ! current_user_can( 'delete_plugins' ) ) {
			wp_send_json_error( esc_html__( 'You do not have permission to delete plugins.', 'plugin-hub' ) );
		}

		$repo_name = isset( $_POST['repo'] ) ? sanitize_text_field( wp_unslash( $_POST['repo'] ) ) : '';
		$result    = $this->delete_plugin_by_repo( $repo_name, $this->requested_force() );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( esc_html__( 'Plugin deleted successfully.', 'plugin-hub' ) );
	}

	/**
	 * Verify plugin update version.
	 *
	 * @since 1.0.0
	 */
	public function verify_plugin_update() {
		check_ajax_referer( 'plugin-hub-nonce', 'nonce' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error( esc_html__( 'You do not have permission to verify plugin updates.', 'plugin-hub' ) );
		}

		$repo_name        = isset( $_POST['repo'] ) ? sanitize_text_field( wp_unslash( $_POST['repo'] ) ) : '';
		$expected_version = isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';

		if ( empty( $repo_name ) || empty( $expected_version ) || ! $this->is_valid_repo_name( $repo_name ) || ! $this->is_valid_version( $expected_version ) ) {
			wp_send_json_error( esc_html__( 'Invalid plugin information.', 'plugin-hub' ) );
		}

		$installed_version = $this->get_installed_plugin_version( $repo_name );

		if ( 0 === version_compare( $installed_version, $expected_version ) ) {
			/* translators: %s: Plugin version */
			wp_send_json_success( sprintf( esc_html__( 'Plugin version verified: %s', 'plugin-hub' ), $installed_version ) );
		}

		/* translators: %1$s: Expected version, %2$s: Found version */
		wp_send_json_error( sprintf( esc_html__( 'Plugin version mismatch. Expected: %1$s, Found: %2$s', 'plugin-hub' ), $expected_version, $installed_version ) );
	}
}
