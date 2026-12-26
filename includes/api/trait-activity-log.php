<?php
/**
 * The activity log and its retention.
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
 * The activity log and its retention.
 *
 * @since 1.9.0
 */
trait API_Activity_Log {

	/**
	 * Append an entry to the activity log.
	 *
	 * @since  1.3.0
	 * @param  string $action  install|update|rollback|activate|deactivate|delete|auto_update|auto_rollback|pin|backup_restore|import|mu_install|mu_update|mu_rollback|mu_auto_update.
	 * @param  string $plugin  Plugin slug (or MU plugin file name).
	 * @param  string $version Version involved.
	 */
	public function log_activity( $action, $plugin, $version = '' ) {
		$user = wp_get_current_user();
		$log  = get_option( 'plugin_hub_activity_log', array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log[] = array(
			'time'    => time(),
			'user'    => $user->exists() ? ( $user->display_name ? $user->display_name : $user->user_login ) : __( 'WordPress Cron', 'plugin-hub' ),
			'action'  => $action,
			'plugin'  => $plugin,
			'version' => $version,
		);

		update_option( 'plugin_hub_activity_log', $this->trim_activity_log( $log ), false );
	}

	/**
	 * Apply the retention settings to a chronological log.
	 *
	 * @since  1.8.0
	 * @access private
	 * @param  array $log Chronological log entries.
	 * @return array
	 */
	private function trim_activity_log( $log ) {
		$days = (int) Settings::get( 'log_days' );
		$max  = max( 1, (int) Settings::get( 'log_max' ) );

		if ( $days > 0 ) {
			$cutoff = time() - $days * DAY_IN_SECONDS;
			$log    = array_values(
				array_filter(
					$log,
					static function ( $entry ) use ( $cutoff ) {
						return (int) ( $entry['time'] ?? 0 ) >= $cutoff;
					}
				)
			);
		}

		if ( count( $log ) > $max ) {
			$log = array_slice( $log, -$max );
		}

		return $log;
	}

	/**
	 * Apply the retention settings to the stored log.
	 *
	 * @since 1.8.0
	 */
	public function prune_activity_log() {
		$log = get_option( 'plugin_hub_activity_log', array() );
		if ( ! is_array( $log ) ) {
			return;
		}

		$trimmed = $this->trim_activity_log( $log );
		if ( count( $trimmed ) !== count( $log ) ) {
			update_option( 'plugin_hub_activity_log', $trimmed, false );
		}
	}

	/**
	 * Return the activity log, most-recent first, with stable entry ids.
	 *
	 * @since  1.3.0
	 * @param  array $filters Optional filters: action, user, search, from, to.
	 * @return array
	 */
	public function get_activity_log( $filters = array() ) {
		$log = get_option( 'plugin_hub_activity_log', array() );
		if ( ! is_array( $log ) ) {
			return array();
		}

		$entries = Policy::activity_ids( array_values( $log ) );
		if ( ! empty( $filters ) ) {
			$entries = Policy::filter_activity( $entries, $filters );
		}

		return array_reverse( $entries );
	}

	/**
	 * Delete activity log entries by id.
	 *
	 * @since 1.8.0
	 * @param string[] $ids Entry ids from get_activity_log().
	 * @return int Number of removed entries.
	 */
	public function delete_activity_entries( $ids ) {
		$log = get_option( 'plugin_hub_activity_log', array() );
		if ( ! is_array( $log ) || empty( $ids ) ) {
			return 0;
		}

		$entries = Policy::activity_ids( array_values( $log ) );
		$ids     = array_map( 'strval', (array) $ids );
		$kept    = array();

		foreach ( $entries as $entry ) {
			if ( in_array( (string) $entry['id'], $ids, true ) ) {
				continue;
			}
			unset( $entry['id'] );
			$kept[] = $entry;
		}

		$removed = count( $entries ) - count( $kept );
		if ( $removed > 0 ) {
			update_option( 'plugin_hub_activity_log', $kept, false );
		}

		return $removed;
	}
}
