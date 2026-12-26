<?php
/**
 * The core plugin class.
 *
 * @package    PluginHub
 * @subpackage PluginHub/includes
 * @since      1.0.0
 */

namespace PluginHub;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin class.
 *
 * Orchestrates the plugin functionality by loading dependencies
 * and defining hooks for the admin area and API.
 *
 * @since 1.0.0
 */
class Main {

	/**
	 * The admin instance.
	 *
	 * @since  1.0.0
	 * @access private
	 * @var    Admin
	 */
	private $admin;

	/**
	 * The API instance.
	 *
	 * @since  1.0.0
	 * @access private
	 * @var    API
	 */
	private $api;

	/**
	 * The MU plugin manager instance.
	 *
	 * @since  1.6.0
	 * @access private
	 * @var    MU_Plugins
	 */
	private $mu_plugins;

	/**
	 * Initialize the class and set its properties.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->load_dependencies();
		$this->define_localization_hooks();
		$this->define_admin_hooks();
		$this->define_api_hooks();
	}

	/**
	 * Register the plugin translation files.
	 *
	 * @since 1.4.0
	 */
	private function define_localization_hooks() {
		add_action( 'init', array( $this, 'load_textdomain' ) );
	}

	/**
	 * Load translations from the bundled languages directory.
	 *
	 * @since 1.4.0
	 */
	public function load_textdomain() {
		load_plugin_textdomain(
			'plugin-hub',
			false,
			dirname( plugin_basename( PLUGIN_HUB_PLUGIN_DIR . 'plugin-hub.php' ) ) . '/languages/'
		);
	}

	/**
	 * Load the required dependencies for this plugin.
	 *
	 * @since  1.0.0
	 * @access private
	 */
	private function load_dependencies() {
		require_once plugin_dir_path( __DIR__ ) . 'includes/admin.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/api.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-mu-plugins.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-policy.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-settings.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-notifier.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-backups.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-config.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-markdown.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-site-health.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-rest.php';
		require_once plugin_dir_path( __DIR__ ) . 'includes/class-job-queue.php';

		$this->api        = new API();
		$this->mu_plugins = new MU_Plugins( $this->api );
		$this->api->set_mu_plugins( $this->mu_plugins );
		$this->admin = new Admin( $this->api, $this->mu_plugins );

		( new Site_Health( $this->api ) )->register_hooks();
		( new Remote_API( $this->api ) )->register_hooks();
		( new Job_Queue( $this->api ) )->register_hooks();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once plugin_dir_path( __DIR__ ) . 'includes/class-cli.php';
			\WP_CLI::add_command( 'plugin-hub', new CLI( $this->api, $this->mu_plugins ) );
		}
	}

	/**
	 * Register all of the hooks related to the admin area functionality.
	 *
	 * @since  1.0.0
	 * @access private
	 */
	private function define_admin_hooks() {
		$this->admin->register_hooks();
		add_action( 'init', __NAMESPACE__ . '\\maybe_upgrade' );
	}

	/**
	 * Register all of the hooks related to the API functionality.
	 *
	 * @since  1.0.0
	 * @access private
	 */
	private function define_api_hooks() {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this->api, 'check_for_plugin_updates' ) );
		add_filter( 'plugins_api', array( $this->api, 'get_plugin_information' ), 20, 3 );
		add_filter( 'auto_update_plugin', array( $this->api, 'filter_core_auto_update' ), 99, 2 );
		add_filter( 'plugin_auto_update_setting_html', array( $this->api, 'filter_auto_update_setting_html' ), 10, 2 );
		add_filter( 'upgrader_pre_download', array( $this->api, 'verify_core_package' ), 9, 4 );
		add_filter( 'upgrader_pre_install', array( $this->api, 'backup_before_core_update' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( $this->api, 'log_core_update' ), 10, 2 );
		add_action( 'wp_ajax_install_github_plugin', array( $this->api, 'ajax_install_github_plugin' ) );
		add_action( 'wp_ajax_activate_github_plugin', array( $this->api, 'ajax_activate_github_plugin' ) );
		add_action( 'wp_ajax_deactivate_github_plugin', array( $this->api, 'ajax_deactivate_github_plugin' ) );
		add_action( 'wp_ajax_update_github_plugin', array( $this->api, 'ajax_update_github_plugin' ) );
		add_action( 'wp_ajax_delete_github_plugin', array( $this->api, 'ajax_delete_github_plugin' ) );
		add_action( 'wp_ajax_verify_plugin_update', array( $this->api, 'verify_plugin_update' ) );
		add_action( 'wp_ajax_get_changelog', array( $this->api, 'ajax_get_changelog' ) );
		add_action( 'wp_ajax_get_plugin_releases', array( $this->api, 'ajax_get_plugin_releases' ) );
		add_action( 'wp_ajax_get_release_diff', array( $this->api, 'ajax_get_release_diff' ) );
		add_action( 'wp_ajax_toggle_beta_plugins', array( $this->admin, 'ajax_toggle_beta_plugins' ) );
		add_action( 'wp_ajax_save_github_token', array( $this->admin, 'ajax_save_github_token' ) );
		add_action( 'wp_ajax_save_autoupdate_setting', array( $this->admin, 'ajax_save_autoupdate_setting' ) );
		add_action( 'wp_ajax_clear_activity_log', array( $this->admin, 'ajax_clear_activity_log' ) );
		$this->mu_plugins->register_hooks();
		add_action( 'plugin_hub_daily_update_check', array( $this->api, 'do_auto_updates_and_notify' ) );
	}
}
