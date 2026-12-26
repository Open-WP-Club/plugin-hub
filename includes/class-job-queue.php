<?php
/**
 * Bulk operations that survive a closed browser tab.
 *
 * A bulk install or update runs one AJAX request per plugin, so the admin sees
 * the progress. Before the first request, the whole list is stored here and a
 * WP-Cron event is scheduled: each finished request removes its job, and if
 * the tab is closed (or the connection drops) the event runs what is left in
 * the background.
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
 * Persistent queue of bulk jobs.
 *
 * @since 1.9.0
 */
class Job_Queue {

	/**
	 * Option holding the queue.
	 *
	 * @var string
	 */
	const OPTION = 'plugin_hub_job_queue';

	/**
	 * Cron hook that runs what the browser left.
	 *
	 * @var string
	 */
	const HOOK = 'plugin_hub_process_queue';

	/**
	 * Seconds the browser has before the background run takes over.
	 *
	 * @var int
	 */
	const GRACE = 120;

	/**
	 * Seconds after which a started job counts as abandoned.
	 *
	 * @var int
	 */
	const STALE = 900;

	/**
	 * Most jobs one background run handles before it schedules the next.
	 *
	 * @var int
	 */
	const BATCH = 5;

	/**
	 * Plugin Hub API.
	 *
	 * @var API
	 */
	private $api;

	/**
	 * Constructor.
	 *
	 * @param API $api Plugin Hub API.
	 */
	public function __construct( API $api ) {
		$this->api = $api;
	}

	/**
	 * Register the AJAX handler and the cron callback.
	 */
	public function register_hooks() {
		add_action( 'wp_ajax_plugin_hub_queue_jobs', array( $this, 'ajax_queue' ) );
		add_action( self::HOOK, array( $this, 'process' ) );
	}

	/**
	 * Stored jobs, keyed by ID.
	 *
	 * @return array<string, array{op: string, repo: string, version: string, user: int, created: int, started: int}>
	 */
	public static function all() {
		$jobs = get_option( self::OPTION, array() );
		return is_array( $jobs ) ? $jobs : array();
	}

	/**
	 * Store the queue; an empty queue removes the option and the cron event.
	 *
	 * @param array $jobs Jobs.
	 */
	private static function store( array $jobs ) {
		if ( ! $jobs ) {
			delete_option( self::OPTION );
			wp_clear_scheduled_hook( self::HOOK );
			return;
		}
		update_option( self::OPTION, $jobs, false );
	}

	/**
	 * Add jobs and schedule the background run.
	 *
	 * @param array $jobs    List of arrays with op (install|update), repo and version.
	 * @param int   $user_id User who started them.
	 * @return string[] Job IDs, in order.
	 */
	public static function add( array $jobs, $user_id ) {
		$queue = self::all();
		$ids   = array();
		$now   = time();

		foreach ( $jobs as $job ) {
			$id           = substr( md5( wp_rand() . '|' . microtime() . '|' . count( $queue ) ), 0, 12 );
			$queue[ $id ] = array(
				'op'      => (string) $job['op'],
				'repo'    => (string) $job['repo'],
				'version' => (string) $job['version'],
				'user'    => (int) $user_id,
				'created' => $now,
				'started' => 0,
			);
			$ids[]        = $id;
		}

		self::store( $queue );
		if ( $ids && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( $now + self::GRACE, self::HOOK );
		}

		return $ids;
	}

	/**
	 * Mark a job as started, unless something else already runs it.
	 *
	 * An unknown ID is allowed (the request did not come from a queued bulk
	 * action, or the queue was cleared): the caller runs the operation as usual.
	 *
	 * @param string $id Job ID.
	 * @return bool False when the job is already running elsewhere.
	 */
	public static function claim( $id ) {
		$queue = self::all();
		if ( '' === (string) $id || ! isset( $queue[ $id ] ) ) {
			return true;
		}
		if ( $queue[ $id ]['started'] > 0 && time() - $queue[ $id ]['started'] < self::STALE ) {
			return false;
		}
		$queue[ $id ]['started'] = time();
		self::store( $queue );
		return true;
	}

	/**
	 * Remove a finished job.
	 *
	 * @param string $id Job ID.
	 */
	public static function finish( $id ) {
		$queue = self::all();
		if ( '' === (string) $id || ! isset( $queue[ $id ] ) ) {
			return;
		}
		unset( $queue[ $id ] );
		self::store( $queue );
	}

	/**
	 * Number of jobs waiting or running.
	 *
	 * @return int
	 */
	public static function count() {
		return count( self::all() );
	}

	/**
	 * Run what the browser did not, a few jobs per cron run.
	 */
	public function process() {
		$done  = 0;
		$start = time();
		$user  = get_current_user_id();

		foreach ( array_keys( self::all() ) as $id ) {
			if ( $done >= self::BATCH || time() - $start > 60 ) {
				break;
			}

			$job = self::all()[ $id ] ?? null;
			if ( ! $job || ! self::claim( $id ) ) {
				continue;
			}

			// Act as the user who queued the job, so checks and the log match.
			wp_set_current_user( $job['user'] );
			$allowed = 'install' === $job['op'] ? current_user_can( 'install_plugins' ) : current_user_can( 'update_plugins' );
			if ( $allowed ) {
				if ( 'install' === $job['op'] ) {
					$this->api->install_plugin( $job['repo'], $job['version'], true );
				} elseif ( 'update' === $job['op'] ) {
					$this->api->update_plugin( $job['repo'], $job['version'], false, true );
				}
			}
			self::finish( $id );
			++$done;
		}

		wp_set_current_user( $user );

		if ( self::all() && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 60, self::HOOK );
		}
	}

	/**
	 * AJAX: queue the install or update jobs of a bulk action.
	 */
	public function ajax_queue() {
		check_ajax_referer( 'plugin-hub-nonce', 'nonce' );

		$raw  = isset( $_POST['jobs'] ) && is_array( $_POST['jobs'] ) ? wp_unslash( $_POST['jobs'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is validated below.
		$jobs = array();

		foreach ( array_slice( $raw, 0, 100 ) as $job ) {
			$op      = is_array( $job ) ? sanitize_key( (string) ( $job['op'] ?? '' ) ) : '';
			$repo    = is_array( $job ) ? sanitize_text_field( (string) ( $job['repo'] ?? '' ) ) : '';
			$version = is_array( $job ) ? sanitize_text_field( (string) ( $job['version'] ?? '' ) ) : '';

			if ( ! in_array( $op, array( 'install', 'update' ), true ) || ! preg_match( '/^[A-Za-z0-9._-]+$/D', $repo ) || ! preg_match( '/^\d+\.\d+(?:\.\d+)?(?:[.+-][0-9A-Za-z.+-]*)?$/D', $version ) ) {
				wp_send_json_error( esc_html__( 'Invalid plugin information.', 'plugin-hub' ) );
			}
			if ( ! current_user_can( 'install' === $op ? 'install_plugins' : 'update_plugins' ) ) {
				wp_send_json_error( esc_html__( 'You do not have permission.', 'plugin-hub' ) );
			}

			$jobs[] = array(
				'op'      => $op,
				'repo'    => $repo,
				'version' => $version,
			);
		}

		wp_send_json_success( self::add( $jobs, get_current_user_id() ) );
	}
}
