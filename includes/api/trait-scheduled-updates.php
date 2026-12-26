<?php
/**
 * The scheduled run: automatic updates and update reports.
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
 * The scheduled run: automatic updates and update reports.
 *
 * @since 1.9.0
 */
trait API_Scheduled_Updates {

	/**
	 * Why the scheduled run would do nothing right now.
	 *
	 * @since 1.9.0
	 * @return string "window" outside the maintenance window, "recent" when it
	 *                ran less than 20 hours ago, or an empty string.
	 */
	public function get_schedule_skip_reason() {
		$settings = Settings::all();

		if ( ! empty( $settings['window_enabled'] ) && ! Policy::window_open( (array) $settings['window_days'], (int) $settings['window_start'], (int) $settings['window_end'], (int) wp_date( 'w' ), (int) wp_date( 'G' ) ) ) {
			return 'window';
		}

		$last_run = (int) get_option( 'plugin_hub_last_run', 0 );
		if ( $last_run > 0 && time() - $last_run < 20 * HOUR_IN_SECONDS ) {
			return 'recent';
		}

		return '';
	}

	/**
	 * Check for updates, auto-update enabled plugins, and notify the admin.
	 *
	 * Called by the hourly WP Cron event `plugin_hub_daily_update_check`. The
	 * work itself runs at most once a day, only inside the maintenance window
	 * when one is configured, and never touches pinned plugins.
	 *
	 * @since 1.3.0
	 * @param bool $force Ignore the maintenance window and the once-a-day limit.
	 */
	public function do_auto_updates_and_notify( $force = false ) {
		$settings = Settings::all();

		if ( ! $force && '' !== $this->get_schedule_skip_reason() ) {
			return;
		}

		update_option( 'plugin_hub_last_run', time(), false );
		$this->prune_activity_log();
		Backups::prune();

		$repos           = $this->refresh_csv_cache();
		$autoupdate_list = get_option( 'plugin_hub_autoupdate_plugins', array() );
		$delay_days      = (int) $settings['update_delay_days'];
		$updated         = array();
		$available       = array();
		$failed          = array();

		foreach ( $repos as $repo ) {
			if ( ! $this->is_plugin_installed( $repo['name'] ) ) {
				continue;
			}

			$installed_version = $this->get_installed_plugin_version( $repo['name'] );
			if ( ! $this->is_update_allowed( $repo, $installed_version ) ) {
				continue;
			}

			$label = $repo['name'] . ' (v' . $installed_version . ' → v' . $repo['version'] . ')';

			if ( ! in_array( $repo['name'], (array) $autoupdate_list, true ) ) {
				$available[] = $label;
				continue;
			}

			if ( $delay_days > 0 && ! Policy::release_old_enough( $this->get_release_published_at( $repo['name'], $repo['version'] ), $delay_days, time() ) ) {
				/* translators: %d: Number of days. */
				$available[] = $label . ' – ' . sprintf( _n( 'waiting %d day after release', 'waiting %d days after release', $delay_days, 'plugin-hub' ), $delay_days );
				continue;
			}

			$result = $this->update_plugin( $repo['name'], $repo['version'], false, true, 'auto_update' );

			if ( true === $result ) {
				$updated[] = $repo['name'] . ' → v' . $repo['version'];
			} elseif ( is_wp_error( $result ) && 'plugin_hub_rolled_back' === $result->get_error_code() ) {
				$this->log( 'Automatic update rolled back for ' . $repo['name'] . ' v' . $repo['version'] . '.' );
				$failed[] = $label . ' – ' . __( 'rolled back after a failed health check', 'plugin-hub' );
			} else {
				$this->log( 'Automatic update failed for ' . $repo['name'] . ' v' . $repo['version'] . '.' );
				$failed[] = $label;
			}
		}

		if ( $this->mu_plugins ) {
			$mu_summary = $this->mu_plugins->run_auto_updates();
			$updated    = array_merge( $updated, $mu_summary['updated'] );
			$available  = array_merge( $available, $mu_summary['available'] );
			$failed     = array_merge( $failed, $mu_summary['failed'] ?? array() );
			update_option( 'plugin_hub_mu_update_count', count( $mu_summary['available'] ), true );
		}

		$attention = array();
		foreach ( $this->get_catalog_warnings() as $warning ) {
			$attention[] = $warning['message'];
		}

		if ( empty( $updated ) && empty( $available ) && empty( $failed ) && empty( $attention ) ) {
			delete_option( 'plugin_hub_last_notification_hash' );
			return;
		}

		if ( ! Notifier::should_notify( (string) $settings['notify_mode'], $updated, $available, array_merge( $failed, $attention ) ) ) {
			return;
		}

		$notification_hash = hash(
			'sha256',
			(string) wp_json_encode(
				array(
					'updated'   => $updated,
					'available' => $available,
					'failed'    => $failed,
					'attention' => $attention,
				)
			)
		);

		if ( get_option( 'plugin_hub_last_notification_hash', '' ) === $notification_hash ) {
			return;
		}

		if ( $this->send_update_notification( $updated, $available, $failed, $attention ) ) {
			update_option( 'plugin_hub_last_notification_hash', $notification_hash, false );
		}
	}

	/**
	 * Send the update report by e-mail and webhook.
	 *
	 * @since  1.3.0
	 * @access private
	 * @param  array $updated   Plugins that were auto-updated.
	 * @param  array $available Plugins with updates pending manual action.
	 * @param  array $failed    Plugins whose automatic update failed.
	 * @param  array $attention Catalog warnings (withdrawn versions, abandoned plugins).
	 * @return bool Whether a channel accepted the message.
	 */
	private function send_update_notification( $updated, $available, $failed = array(), $attention = array() ) {
		$site_name = get_bloginfo( 'name' );
		$hub_url   = admin_url( 'plugins.php?page=plugin-hub' );

		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] Plugin Hub Update Report', 'plugin-hub' ), $site_name );

		$body = '';

		if ( ! empty( $attention ) ) {
			$body .= __( 'Needs your attention:', 'plugin-hub' ) . "\n";
			foreach ( $attention as $item ) {
				$body .= '  - ' . $item . "\n";
			}
			$body .= "\n";
		}

		if ( ! empty( $updated ) ) {
			$body .= __( 'The following plugins were automatically updated:', 'plugin-hub' ) . "\n";
			foreach ( $updated as $item ) {
				$body .= '  - ' . $item . "\n";
			}
			$body .= "\n";
		}

		if ( ! empty( $failed ) ) {
			$body .= __( 'The automatic update of the following plugins failed. Update them manually from Plugin Hub:', 'plugin-hub' ) . "\n";
			foreach ( $failed as $item ) {
				$body .= '  - ' . $item . "\n";
			}
			$body .= "\n";
		}

		if ( ! empty( $available ) ) {
			$body .= __( 'The following plugins have updates available:', 'plugin-hub' ) . "\n";
			foreach ( $available as $item ) {
				$body .= '  - ' . $item . "\n";
			}
			$body .= "\n";
		}

		/* translators: %s: Plugin Hub admin URL */
		$body .= sprintf( __( 'Manage your plugins: %s', 'plugin-hub' ), $hub_url );

		return Notifier::send( $subject, $body );
	}
}
