<?php
/**
 * Site Health checks for Plugin Hub.
 *
 * @package    PluginHub
 * @subpackage PluginHub/includes
 * @since      1.9.0
 */

namespace PluginHub;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site_Health class.
 *
 * Adds checks to Tools > Site Health for the things Plugin Hub depends on:
 * the scheduled update check, loopback requests (the post-update health check
 * and automatic rollback need them), the backup folder and the GitHub token.
 * The two checks that make HTTP requests run asynchronously.
 *
 * @since 1.9.0
 */
class Site_Health {

	/**
	 * REST namespace of the asynchronous checks.
	 */
	const REST_NAMESPACE = 'plugin-hub/v1';

	/**
	 * Cron hook of the update check.
	 */
	const CRON_HOOK = 'plugin_hub_daily_update_check';

	/**
	 * The API instance.
	 *
	 * @var API
	 */
	private $api;

	/**
	 * Initialize the class.
	 *
	 * @param API $api API instance.
	 */
	public function __construct( API $api ) {
		$this->api = $api;
	}

	/**
	 * Register the hooks.
	 */
	public function register_hooks() {
		add_filter( 'site_status_tests', array( $this, 'register_tests' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Add the Plugin Hub checks.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public function register_tests( $tests ) {
		$tests['direct']['plugin_hub_cron']    = array(
			'label' => __( 'Plugin Hub update check is scheduled', 'plugin-hub' ),
			'test'  => array( $this, 'test_cron' ),
		);
		$tests['direct']['plugin_hub_backups'] = array(
			'label' => __( 'Plugin Hub can store backups', 'plugin-hub' ),
			'test'  => array( $this, 'test_backups' ),
		);
		$tests['direct']['plugin_hub_catalog'] = array(
			'label' => __( 'Catalog plugins are maintained and not withdrawn', 'plugin-hub' ),
			'test'  => array( $this, 'test_catalog' ),
		);

		foreach ( array( 'loopback', 'github' ) as $name ) {
			$tests['async'][ 'plugin_hub_' . $name ] = array(
				'label'             => 'loopback' === $name ? __( 'Plugin Hub can check the site after updates', 'plugin-hub' ) : __( 'Plugin Hub can reach GitHub', 'plugin-hub' ),
				'test'              => rest_url( self::REST_NAMESPACE . '/site-health/' . $name ),
				'has_rest'          => true,
				'async_direct_test' => array( $this, 'test_' . $name ),
			);
		}

		return $tests;
	}

	/**
	 * REST routes of the asynchronous checks.
	 */
	public function register_routes() {
		foreach ( array( 'loopback', 'github' ) as $name ) {
			register_rest_route(
				self::REST_NAMESPACE,
				'/site-health/' . $name,
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'test_' . $name ),
					'permission_callback' => static function () {
						return current_user_can( 'view_site_health_checks' );
					},
				)
			);
		}
	}

	/**
	 * A result in the format Site Health expects.
	 *
	 * @param string $test        Test name.
	 * @param string $status      good, recommended or critical.
	 * @param string $label       Heading.
	 * @param string $description Explanation (HTML).
	 * @param string $actions     Actions (HTML).
	 * @return array
	 */
	private function result( $test, $status, $label, $description, $actions = '' ) {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Plugin Hub', 'plugin-hub' ),
				'color' => 'good' === $status ? 'blue' : ( 'critical' === $status ? 'red' : 'orange' ),
			),
			'description' => $description,
			'actions'     => $actions,
			'test'        => $test,
		);
	}

	/**
	 * Link to a Plugin Hub screen, used as an action.
	 *
	 * @param string $filter View.
	 * @param string $text   Link text.
	 * @return string
	 */
	private function hub_link( $filter, $text ) {
		return '<p><a href="' . esc_url( page_url( array( 'filter' => $filter ) ) ) . '">' . esc_html( $text ) . '</a></p>';
	}

	/**
	 * Installed catalog plugins are neither withdrawn releases nor abandoned.
	 *
	 * @return array
	 */
	public function test_catalog() {
		$warnings  = $this->api->get_catalog_warnings();
		$withdrawn = array_filter(
			$warnings,
			static function ( $warning ) {
				return 'withdrawn' === $warning['type'];
			}
		);

		if ( ! $warnings ) {
			return $this->result(
				'plugin_hub_catalog',
				'good',
				__( 'Catalog plugins are maintained and not withdrawn', 'plugin-hub' ),
				'<p>' . esc_html__( 'None of the installed Open WP Club plugins runs a withdrawn release or is marked as no longer maintained.', 'plugin-hub' ) . '</p>'
			);
		}

		$list = '<ul>';
		foreach ( $warnings as $warning ) {
			$list .= '<li>' . esc_html( $warning['message'] ) . '</li>';
		}
		$list .= '</ul>';

		return $this->result(
			'plugin_hub_catalog',
			$withdrawn ? 'critical' : 'recommended',
			$withdrawn ? __( 'A withdrawn plugin release is installed', 'plugin-hub' ) : __( 'An installed plugin is no longer maintained', 'plugin-hub' ),
			'<p>' . esc_html__( 'The Open WP Club catalog marks these plugins:', 'plugin-hub' ) . '</p>' . $list,
			$this->hub_link( 'installed', __( 'Open Plugin Hub', 'plugin-hub' ) )
		);
	}

	/**
	 * The hourly update check is scheduled and WP-Cron is running.
	 *
	 * @return array
	 */
	public function test_cron() {
		$next = wp_next_scheduled( self::CRON_HOOK );

		if ( ! $next ) {
			return $this->result(
				'plugin_hub_cron',
				'critical',
				__( 'The Plugin Hub update check is not scheduled', 'plugin-hub' ),
				'<p>' . esc_html__( 'Automatic updates and update reports do not run. Deactivate and activate Plugin Hub to schedule the check again.', 'plugin-hub' ) . '</p>'
			);
		}

		// The event repeats hourly; far in the past means WP-Cron is not running.
		if ( $next < time() - 3 * HOUR_IN_SECONDS ) {
			return $this->result(
				'plugin_hub_cron',
				'recommended',
				__( 'Scheduled tasks are not running', 'plugin-hub' ),
				'<p>' . esc_html(
					sprintf(
						/* translators: %s: Human readable time difference. */
						__( 'The Plugin Hub update check was due %s ago and has not run. Automatic updates wait until WP-Cron runs again; if DISABLE_WP_CRON is set, make sure a server cron job calls wp-cron.php.', 'plugin-hub' ),
						human_time_diff( $next )
					)
				) . '</p>'
			);
		}

		return $this->result(
			'plugin_hub_cron',
			'good',
			__( 'The Plugin Hub update check is scheduled', 'plugin-hub' ),
			'<p>' . esc_html__( 'Plugin Hub checks for updates every hour and installs the ones you allow inside the maintenance window.', 'plugin-hub' ) . '</p>'
		);
	}

	/**
	 * Backups can be written and are protected from the web.
	 *
	 * @return array
	 */
	public function test_backups() {
		$actions = $this->hub_link( 'settings', __( 'Backup settings', 'plugin-hub' ) );

		if ( ! Settings::get( 'backup_enabled' ) ) {
			return $this->result(
				'plugin_hub_backups',
				'recommended',
				__( 'Plugin Hub backups are turned off', 'plugin-hub' ),
				'<p>' . esc_html__( 'Without a backup, a failed update can only be undone by downloading the previous release from GitHub again.', 'plugin-hub' ) . '</p>',
				$actions
			);
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			return $this->result(
				'plugin_hub_backups',
				'critical',
				__( 'Plugin Hub cannot create backups', 'plugin-hub' ),
				'<p>' . esc_html__( 'The PHP zip extension is missing, so no backup is made before an update. Ask your host to enable it.', 'plugin-hub' ) . '</p>'
			);
		}

		$dir    = Backups::get_dir();
		$parent = dirname( $dir );
		if ( ! ( is_dir( $dir ) ? wp_is_writable( $dir ) : wp_is_writable( $parent ) ) ) {
			return $this->result(
				'plugin_hub_backups',
				'critical',
				__( 'Plugin Hub cannot write its backups', 'plugin-hub' ),
				'<p>' . esc_html(
					sprintf(
						/* translators: %s: Directory path. */
						__( 'The folder %s is not writable, so no backup is made before an update.', 'plugin-hub' ),
						$dir
					)
				) . '</p>'
			);
		}

		return $this->result(
			'plugin_hub_backups',
			'good',
			__( 'Plugin Hub can store backups', 'plugin-hub' ),
			'<p>' . esc_html__( 'A backup is stored before every update. On Apache the folder is closed to visitors by an .htaccess file; on Nginx, deny access to it in the server configuration.', 'plugin-hub' ) . '</p>',
			$actions
		);
	}

	/**
	 * Loopback requests work, so the post-update health check means something.
	 *
	 * @return array
	 */
	public function test_loopback() {
		$label = __( 'Plugin Hub can check the site after updates', 'plugin-hub' );

		if ( ! Settings::get( 'auto_rollback' ) ) {
			return $this->result(
				'plugin_hub_loopback',
				'recommended',
				__( 'Automatic rollback is turned off', 'plugin-hub' ),
				'<p>' . esc_html__( 'Plugin Hub does not check the site after an update, so a broken release stays installed until someone notices.', 'plugin-hub' ) . '</p>',
				$this->hub_link( 'settings', __( 'Update settings', 'plugin-hub' ) )
			);
		}

		$status = $this->api->loopback_status();

		if ( 'unreachable' === $status ) {
			return $this->result(
				'plugin_hub_loopback',
				'recommended',
				__( 'Plugin Hub cannot check the site after updates', 'plugin-hub' ),
				'<p>' . esc_html__( 'The site cannot request its own pages (a loopback request). The health check after an update then counts as passed, so a release that breaks the site is not rolled back automatically. Ask your host to allow loopback requests.', 'plugin-hub' ) . '</p>'
			);
		}

		if ( 'broken' === $status ) {
			return $this->result(
				'plugin_hub_loopback',
				'critical',
				__( 'The site answers with an error', 'plugin-hub' ),
				'<p>' . esc_html__( 'The home page or the login page returns a server error or a fatal error. Plugin Hub would roll back every update while this lasts.', 'plugin-hub' ) . '</p>'
			);
		}

		return $this->result(
			'plugin_hub_loopback',
			'good',
			$label,
			'<p>' . esc_html__( 'After each update Plugin Hub loads the home and login pages and restores the previous version if they fail.', 'plugin-hub' ) . '</p>'
		);
	}

	/**
	 * GitHub is reachable and the token, if any, is accepted.
	 *
	 * @return array
	 */
	public function test_github() {
		$check   = $this->api->check_github_access();
		$actions = $this->hub_link( 'all', __( 'GitHub token settings', 'plugin-hub' ) );

		if ( 'unreachable' === $check['status'] ) {
			return $this->result(
				'plugin_hub_github',
				'critical',
				__( 'Plugin Hub cannot reach GitHub', 'plugin-hub' ),
				'<p>' . esc_html__( 'Updates and the plugin list are loaded from GitHub. Plugin Hub keeps working with the last known catalog, but finds no new releases until GitHub can be reached.', 'plugin-hub' ) . '</p>'
			);
		}

		if ( 'invalid_token' === $check['status'] ) {
			return $this->result(
				'plugin_hub_github',
				'critical',
				__( 'GitHub rejects the Plugin Hub token', 'plugin-hub' ),
				'<p>' . esc_html__( 'The GitHub token is invalid or expired. Requests fall back to the anonymous limit of 60 per hour. Create a new token and save it in Plugin Hub or in wp-config.php.', 'plugin-hub' ) . '</p>',
				$actions
			);
		}

		$usage = '<p>' . esc_html(
			sprintf(
				/* translators: 1: Remaining requests, 2: Request limit. */
				__( '%1$d of %2$d GitHub API requests left this hour.', 'plugin-hub' ),
				$check['remaining'],
				$check['limit']
			)
		) . '</p>';

		if ( 'anonymous' === $check['status'] ) {
			return $this->result(
				'plugin_hub_github',
				$check['remaining'] < 10 ? 'recommended' : 'good',
				__( 'Plugin Hub reaches GitHub without a token', 'plugin-hub' ),
				'<p>' . esc_html__( 'Anonymous requests are limited to 60 per hour per server IP. A token raises the limit to 5,000; it needs no permissions for public repositories.', 'plugin-hub' ) . '</p>' . $usage,
				$actions
			);
		}

		return $this->result(
			'plugin_hub_github',
			$check['remaining'] < 50 ? 'recommended' : 'good',
			__( 'Plugin Hub reaches GitHub with a valid token', 'plugin-hub' ),
			$usage
		);
	}
}
