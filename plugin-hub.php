<?php
/**
 * Plugin Name:             Plugin Hub
 * Plugin URI:              https://github.com/Open-WP-Club/plugin-hub
 * Description:             Installs, updates, and manages plugins published by Open WP Club through GitHub.
 * Version:                 1.10.0
 * Author:                  Open WP Club
 * Author URI:              https://openwpclub.com
 * License:                 GPL-2.0+
 * License URI:             http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:             plugin-hub
 * Domain Path:             /languages
 * Requires at least:       6.8
 * Requires PHP:            8.2
 * Tested up to:            7.2
 * Update URI:              https://github.com/Open-WP-Club/plugin-hub
 *
 * @package PluginHub
 */

namespace PluginHub;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

define( 'PLUGIN_HUB_VERSION', '1.10.0' );
define( 'PLUGIN_HUB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'PLUGIN_HUB_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'PLUGIN_HUB_ORGANIZATION', 'Open-WP-Club' );

/**
 * Return the configured GitHub token.
 *
 * A wp-config.php constant takes precedence over the database option so
 * production credentials do not need to be stored in wp_options.
 *
 * @since 1.4.0
 * @return string
 */
function get_github_token() {
	if ( defined( 'PLUGIN_HUB_GITHUB_TOKEN' ) && is_string( PLUGIN_HUB_GITHUB_TOKEN ) && '' !== trim( PLUGIN_HUB_GITHUB_TOKEN ) ) {
		return trim( PLUGIN_HUB_GITHUB_TOKEN );
	}

	$token = get_option( 'plugin_hub_github_token', '' );
	return is_string( $token ) ? trim( $token ) : '';
}

/**
 * Check whether the GitHub token is managed in wp-config.php.
 *
 * @since 1.4.0
 * @return bool
 */
function is_github_token_managed_by_config() {
	return defined( 'PLUGIN_HUB_GITHUB_TOKEN' ) && is_string( PLUGIN_HUB_GITHUB_TOKEN ) && '' !== trim( PLUGIN_HUB_GITHUB_TOKEN );
}

// Include the main class.
require_once PLUGIN_HUB_PLUGIN_DIR . 'includes/main.php';

/**
 * Schedule the daily update-check cron event on activation.
 *
 * @since 1.3.0
 */
function activate_plugin_hub() {
	if ( ! wp_next_scheduled( 'plugin_hub_daily_update_check' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'plugin_hub_daily_update_check' );
	}
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\activate_plugin_hub' );

/**
 * Migrate stored state after an update.
 *
 * The update check used to run as a daily event. It now runs hourly so the
 * optional maintenance window can be honoured, and the callback limits the
 * actual work to once a day.
 *
 * The marker is autoloaded because this check runs on every request; before
 * 1.9.0 it was stored without autoload and cost one query per page view.
 *
 * @since 1.8.0
 */
function maybe_upgrade() {
	if ( '1.10.0' === get_option( 'plugin_hub_db_version', '' ) ) {
		return;
	}

	wp_clear_scheduled_hook( 'plugin_hub_daily_update_check' );
	wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'plugin_hub_daily_update_check' );
	migrate_core_auto_updates();
	set_option_autoload();
	update_option( 'plugin_hub_db_version', '1.10.0', true );
}

/**
 * Autoload only what most admin page views read.
 *
 * The update count feeds the menu badge on every admin page. Everything else
 * (catalog copies, logs, settings, the auto-update list) is read on Plugin
 * Hub's own screens or during scheduled work, so loading it on every request
 * only costs memory. Options written before 1.9.0 were autoloaded by default.
 *
 * @since 1.9.0
 */
function set_option_autoload() {
	if ( ! function_exists( 'wp_set_option_autoload_values' ) ) {
		return;
	}

	$values = array( 'plugin_hub_mu_update_count' => true );
	foreach ( array( 'plugin_hub_github_plugins', 'plugin_hub_show_beta', 'plugin_hub_autoupdate_plugins', 'plugin_hub_settings', 'plugin_hub_pins', 'plugin_hub_failed_versions', 'plugin_hub_activity_log', 'plugin_hub_last_known_repos', 'plugin_hub_supporters', 'plugin_hub_last_run', 'plugin_hub_last_notification_hash', 'plugin_hub_github_token', 'plugin_hub_mu_autoupdate', 'plugin_hub_mu_last_known', 'plugin_hub_mu_versions', 'plugin_hub_mu_descriptions' ) as $option ) {
		$values[ $option ] = false;
	}
	wp_set_option_autoload_values( $values );
}

/**
 * Move core auto-update opt-ins of catalog plugins into Plugin Hub.
 *
 * Since 1.9.0 WordPress' background updater leaves catalog plugins to Plugin
 * Hub, so a plugin switched on in the core Plugins screen keeps updating
 * automatically, now with backups, the health check and the schedule.
 *
 * @since 1.9.0
 */
function migrate_core_auto_updates() {
	$core  = get_site_option( 'auto_update_plugins', array() );
	$repos = get_option( 'plugin_hub_last_known_repos', array() );
	if ( ! is_array( $core ) || empty( $core ) || ! is_array( $repos ) || empty( $repos ) ) {
		return;
	}

	$names = array();
	foreach ( $repos as $repo ) {
		if ( isset( $repo['name'] ) && is_string( $repo['name'] ) ) {
			$names[ strtolower( $repo['name'] ) ] = $repo['name'];
		}
	}

	$hub   = get_option( 'plugin_hub_autoupdate_plugins', array() );
	$hub   = is_array( $hub ) ? $hub : array();
	$keep  = array();
	$moved = false;

	foreach ( $core as $plugin_file ) {
		$slug = strtolower( dirname( (string) $plugin_file ) );
		if ( isset( $names[ $slug ] ) ) {
			$hub[] = $names[ $slug ];
			$moved = true;
		} else {
			$keep[] = $plugin_file;
		}
	}

	if ( $moved ) {
		update_option( 'plugin_hub_autoupdate_plugins', array_values( array_unique( $hub ) ), false );
		update_site_option( 'auto_update_plugins', $keep );
	}
}

/**
 * Remove the cron event on deactivation.
 *
 * @since 1.3.0
 */
function deactivate_plugin_hub() {
	wp_clear_scheduled_hook( 'plugin_hub_daily_update_check' );
	wp_clear_scheduled_hook( 'plugin_hub_process_queue' );
}
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\deactivate_plugin_hub' );

/**
 * Begins execution of the plugin.
 *
 * @since 1.0.0
 */
function run_plugin_hub() {
	new Main();
}

run_plugin_hub();
