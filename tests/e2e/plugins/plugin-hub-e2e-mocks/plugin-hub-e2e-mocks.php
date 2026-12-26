<?php
/**
 * Plugin Name: Plugin Hub E2E Mocks
 * Description: Test-only helper for the Plugin Hub end-to-end suite. Answers every GitHub request with local fixtures so the tests never touch the network. Never install this on a real site.
 * Version:     1.0.0
 * Requires PHP: 8.2
 *
 * @package PluginHub
 */

// phpcs:disable WordPress.WP.AlternativeFunctions,WordPress.Security.NonceVerification.Missing -- Test fixture.

namespace PluginHub\E2E;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ORG       = 'Open-WP-Club';
const DEMO      = 'hub-e2e-demo';
const BETA      = 'hub-e2e-beta';
const MU_FILE   = 'hub-e2e-mu.php';
const MU_PATH   = 'mu-plugins/e2e/hub-e2e-mu.php';
const STATE_KEY = 'plugin_hub_e2e_state';
const COUNT_KEY = 'plugin_hub_e2e_requests';

/**
 * Versions of the demo plugin that exist as GitHub releases.
 */
const DEMO_RELEASES = array( '1.0.0', '1.1.0' );

/**
 * Current fixture state, changed by the tests through admin-ajax.
 *
 * - tamper:    "yes" serves release zips that differ from their published SHA-256.
 * - sha_files: "no" removes the {repo}.zip.sha256 release assets.
 * - yanked:    comma-separated demo versions the catalog withdraws (yank_reason explains).
 * - abandoned: "yes", or a note, marks the demo plugin as no longer maintained.
 * - requires_php: PHP version the catalog says the current demo release needs.
 *
 * @return array{demo_version: string, mu_version: string, health: string, tamper: string, sha_files: string}
 */
function state() {
	$state = get_option( STATE_KEY, array() );
	return array_merge(
		array(
			'demo_version' => '1.0.0',
			'mu_version'   => '1.0.0',
			'health'       => 'ok',
			'tamper'       => 'no',
			'sha_files'    => 'yes',
			'yanked'       => '',
			'yank_reason'  => '',
			'abandoned'    => '',
			'requires_php' => '',
		),
		is_array( $state ) ? $state : array()
	);
}

/**
 * Count a mocked request, so tests can see what WordPress fetched.
 *
 * @param string $what Counter name.
 */
function count_request( $what ) {
	$counts          = get_option( COUNT_KEY, array() );
	$counts          = is_array( $counts ) ? $counts : array();
	$counts[ $what ] = ( $counts[ $what ] ?? 0 ) + 1;
	update_option( COUNT_KEY, $counts, false );
}

/**
 * Build a fake HTTP response.
 *
 * @param int    $code    Status code.
 * @param string $body    Body.
 * @param array  $headers Headers (lower-case names).
 * @return array
 */
function response( $code, $body = '', $headers = array() ) {
	return array(
		'headers'  => $headers,
		'body'     => $body,
		'response' => array(
			'code'    => $code,
			'message' => 200 === $code ? 'OK' : 'Mocked',
		),
		'cookies'  => array(),
		'filename' => null,
	);
}

/**
 * JSON response.
 *
 * @param mixed $data Data.
 * @return array
 */
function json( $data ) {
	return response( 200, (string) wp_json_encode( $data ), array( 'content-type' => 'application/json' ) );
}

/**
 * Path of the (cached) release zip of the demo plugin.
 *
 * The archive is built once per version so its SHA-256 stays stable.
 *
 * @param string $version Version.
 * @return string
 */
function demo_zip( $version, $tampered = false ) {
	$dir  = wp_upload_dir( null, false )['basedir'] . '/plugin-hub-e2e';
	$path = $dir . '/' . DEMO . '-' . $version . ( $tampered ? '-tampered' : '' ) . '-v2.zip';

	if ( ! is_file( $path ) ) {
		wp_mkdir_p( $dir );
		$zip = new \ZipArchive();
		$zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
		$zip->addFromString(
			DEMO . '/' . DEMO . '.php',
			"<?php\n/**\n * Plugin Name: Hub E2E Demo\n * Description: Fixture plugin served by the Plugin Hub e2e mocks.\n * Version: {$version}\n */\n" . ( $tampered ? "// Changed after the release was published.\n" : '' )
		);
		$zip->addFromString( DEMO . '/readme.txt', "=== Hub E2E Demo ===\n" );
		if ( '1.0.0' !== $version ) {
			$zip->addFromString( DEMO . '/includes/feature.php', "<?php\n// Added in {$version}.\n" );
		}
		$zip->close();
	}

	return $path;
}

/**
 * README.MD of the MU repository with the table Plugin Hub reads names from.
 *
 * @return string
 */
function mu_readme() {
	return "# MU plugins\n\n<!-- PLUGIN_LIST_START -->\n| Plugin Name | Description | Version | WP | PHP |\n|---|---|---:|---:|---:|\n"
		. '| [Hub E2E MU](' . MU_PATH . ') | Fixture MU plugin for the end-to-end tests. | ' . state()['mu_version'] . " | 6.5+ | 8.2+ |\n"
		. "<!-- PLUGIN_LIST_END -->\n";
}

/**
 * Source of the fixture MU plugin.
 *
 * @param string $version Version.
 * @return string
 */
function mu_source( $version ) {
	return "<?php\n/**\n * Plugin Name: Hub E2E MU\n * Version: {$version}\n */\n";
}

/**
 * The catalog.json served for the Open WP Club organisation.
 *
 * @return array
 */
function catalog() {
	$state   = state();
	$version = $state['demo_version'];
	$yanked  = array();
	foreach ( array_filter( array_map( 'trim', explode( ',', $state['yanked'] ) ) ) as $yanked_version ) {
		$yanked[ $yanked_version ] = $state['yank_reason'];
	}

	return array(
		'products' => array(
			array(
				'type'         => 'plugin',
				'repo_name'    => DEMO,
				'display_name' => 'Hub E2E Demo',
				'description'  => 'Fixture plugin for the end-to-end tests.',
				'version'      => $version,
				'repo_url'     => 'https://github.com/' . ORG . '/' . DEMO,
				'sha256'       => hash_file( 'sha256', demo_zip( $version ) ),
				'tested'       => '7.2',
				'requires_php' => $state['requires_php'],
				'yanked'       => (object) $yanked,
				'abandoned'    => 'yes' === $state['abandoned'] ? true : $state['abandoned'],
				'replaced_by'  => '' !== $state['abandoned'] ? BETA : '',
			),
			array(
				'type'         => 'plugin',
				'repo_name'    => BETA,
				'display_name' => 'Hub E2E Beta',
				'description'  => 'Fixture beta plugin (below 1.0.0).',
				'version'      => '0.3.0',
				'repo_url'     => 'https://github.com/' . ORG . '/' . BETA,
			),
			array(
				'type'      => 'app',
				'repo_name' => 'not-a-plugin',
				'version'   => '1.0.0',
				'repo_url'  => 'https://github.com/' . ORG . '/not-a-plugin',
			),
		),
	);
}

/**
 * A GitHub release object.
 *
 * @param string $version Version.
 * @return array
 */
function release( $version ) {
	return array(
		'tag_name'     => 'v' . $version,
		'name'         => 'Version ' . $version,
		'draft'        => false,
		// 30 days old, and the same all day so ETags stay valid between requests.
		'published_at' => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( 'today midnight' ) - 30 * DAY_IN_SECONDS ),
		'body'         => "## What's new in {$version}\n\n- **Faster** loading\n- Fixed `wp_cache` use\n\nSee [the docs](https://example.org/docs).",
		'assets'       => array(
			array(
				'name'                 => DEMO . '.zip',
				'browser_download_url' => 'https://github.com/' . ORG . '/' . DEMO . '/releases/download/v' . $version . '/' . DEMO . '.zip',
			),
			array(
				'name'                 => DEMO . '.zip.sha256',
				'browser_download_url' => 'https://github.com/' . ORG . '/' . DEMO . '/releases/download/v' . $version . '/' . DEMO . '.zip.sha256',
			),
		),
	);
}

/**
 * Answer a GitHub request with fixtures.
 *
 * @param false|array|\WP_Error $pre  Short-circuit value.
 * @param array                 $args Request arguments.
 * @param string                $url  Request URL.
 * @return false|array
 */
function mock_request( $pre, $args, $url ) {
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );

	// The post-update health check is a loopback request; make it deterministic.
	if ( false !== strpos( $url, 'plugin_hub_health=' ) ) {
		return 'fail' === state()['health']
			? response( 500, '<p>There has been a critical error on this website.</p>' )
			: response( 200, '<html><body>ok</body></html>' );
	}

	// WordPress.org update checks: nothing to offer, so only Plugin Hub's
	// entries are in update_plugins and the tests do not depend on the network.
	if ( 'api.wordpress.org' === $host && preg_match( '#^/(plugins|themes)/update-check/#', $path ) ) {
		return json(
			array(
				'plugins'      => array(),
				'themes'       => array(),
				'translations' => array(),
				'no_update'    => array(),
			)
		);
	}

	$github_hosts = array( 'github.com', 'api.github.com', 'raw.githubusercontent.com', 'codeload.github.com', 'objects.githubusercontent.com' );
	if ( ! in_array( $host, $github_hosts, true ) ) {
		return $pre;
	}

	$state = state();

	if ( 'raw.githubusercontent.com' === $host && '/' . ORG . '/.github/main/catalog.json' === $path ) {
		return json( catalog() );
	}

	if ( 'api.github.com' === $host && '/rate_limit' === $path ) {
		return json(
			array(
				'resources' => array(
					'core' => array(
						'limit'     => 60,
						'remaining' => 57,
						'reset'     => time() + HOUR_IN_SECONDS,
					),
				),
			)
		);
	}

	if ( 'raw.githubusercontent.com' === $host && '/' . ORG . '/mu-plugin/main/README.MD' === $path ) {
		return response( 200, mu_readme() );
	}

	// GitHub answers 304 to a matching If-None-Match; count both kinds.
	if ( 'api.github.com' === $host && '/repos/' . ORG . '/' . DEMO . '/releases' === $path ) {
		$body = (string) wp_json_encode( array_map( __NAMESPACE__ . '\release', array_reverse( DEMO_RELEASES ) ) );
		$etag = '"' . md5( $body ) . '"';
		if ( ( $args['headers']['If-None-Match'] ?? '' ) === $etag ) {
			count_request( 'releases_304' );
			return response( 304, '', array( 'etag' => $etag ) );
		}
		count_request( 'releases_200' );
		return response(
			200,
			$body,
			array(
				'content-type' => 'application/json',
				'etag'         => $etag,
			)
		);
	}

	if ( 'api.github.com' === $host && '/repos/' . ORG . '/mu-plugin/git/trees/main' === $path ) {
		return json(
			array(
				'truncated' => false,
				'tree'      => array(
					array(
						'path' => MU_PATH,
						'type' => 'blob',
						'sha'  => sha1( 'blob ' . strlen( mu_source( $state['mu_version'] ) ) . "\0" . mu_source( $state['mu_version'] ) ),
					),
				),
			)
		);
	}

	if ( 'raw.githubusercontent.com' === $host && '/' . ORG . '/mu-plugin/main/' . MU_PATH === $path ) {
		return response( 200, mu_source( $state['mu_version'] ) );
	}

	if ( 'api.github.com' === $host && preg_match( '#^/repos/' . ORG . '/' . DEMO . '/releases/tags/v?([0-9.]+)$#', $path, $match ) ) {
		return in_array( $match[1], DEMO_RELEASES, true ) ? json( release( $match[1] ) ) : response( 404, '{"message":"Not Found"}' );
	}

	// release.yml publishes "<sha256>  <repo>.zip" next to every zip. Real
	// tags carry the "v" prefix; the bare tag 404s like it does on GitHub.
	if ( 'github.com' === $host && preg_match( '#^/' . ORG . '/' . DEMO . '/releases/download/v([0-9.]+)/' . DEMO . '\.zip\.sha256$#', $path, $match ) ) {
		if ( 'yes' !== $state['sha_files'] || ! in_array( $match[1], DEMO_RELEASES, true ) ) {
			return response( 404 );
		}
		return response( 200, hash_file( 'sha256', demo_zip( $match[1] ) ) . '  ' . DEMO . ".zip\n" );
	}

	if ( 'github.com' === $host && preg_match( '#^/' . ORG . '/' . DEMO . '/releases/download/v?([0-9.]+)/' . DEMO . '\.zip$#', $path, $match ) ) {
		if ( ! in_array( $match[1], DEMO_RELEASES, true ) ) {
			return response( 404 );
		}

		if ( 'HEAD' === ( $args['method'] ?? 'GET' ) ) {
			return response( 302, '', array( 'location' => 'https://objects.githubusercontent.com/' . DEMO . '.zip' ) );
		}

		count_request( 'zip_' . $match[1] );
		$zip = demo_zip( $match[1], 'yes' === $state['tamper'] );
		if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			copy( $zip, $args['filename'] );
			$reply             = response( 200 );
			$reply['filename'] = $args['filename'];
			return $reply;
		}

		return response( 200, (string) file_get_contents( $zip ) );
	}

	// Anything else on GitHub (beta plugin releases, ...) does not exist.
	return response( 404, '{"message":"Not Found"}' );
}
add_filter( 'pre_http_request', __NAMESPACE__ . '\mock_request', 1, 3 );

/**
 * Forget every Plugin Hub cache so the next page load reads the fixtures.
 */
function flush_hub_caches() {
	// Per-release checksums are cached; fixture changes must be seen at once.
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_plugin\\_hub\\_sha\\_%' OR option_name LIKE '\\_transient\\_timeout\\_plugin\\_hub\\_sha\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	wp_cache_flush();

	foreach ( array( 'plugin_hub_catalog_cache_v1', 'plugin_hub_catalog_retry_v1', 'plugin_hub_mu_catalog_v1', 'plugin_hub_mu_retry_v1', 'plugin_hub_mu_fetch_retry_v1', 'plugin_hub_mu_lock_v1', 'plugin_hub_rate_limit' ) as $transient ) {
		delete_transient( $transient );
	}
	delete_site_transient( 'update_plugins' );
	wp_clean_plugins_cache( false );
}

/**
 * Admin-ajax endpoint the tests use to change the fixtures or reset the site.
 *
 * POST action=plugin_hub_e2e, op=state|reset, plus state fields.
 */
function ajax_control() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'forbidden', 403 );
	}

	$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';

	if ( 'reset' === $op ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';

		foreach ( array( DEMO ) as $slug ) {
			foreach ( array_keys( get_plugins() ) as $file ) {
				if ( 0 === strpos( $file, $slug . '/' ) ) {
					deactivate_plugins( $file, true );
					delete_plugins( array( $file ) );
				}
			}
		}

		$mu_dir = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
		wp_delete_file( $mu_dir . '/' . MU_FILE );

		global $wpdb;
		// Every Plugin Hub option except the upgrade marker, plus this fixture's state.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE ( option_name LIKE 'plugin\\_hub\\_%' AND option_name <> 'plugin_hub_db_version' ) OR option_name LIKE '\\_transient\\_plugin\\_hub\\_%' OR option_name LIKE '\\_transient\\_timeout\\_plugin\\_hub\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_flush();

		$uploads = wp_upload_dir( null, false )['basedir'];
		foreach ( array( 'plugin-hub-backups', 'plugin-hub-mu-backups' ) as $folder ) {
			if ( is_dir( $uploads . '/' . $folder ) ) {
				global $wp_filesystem;
				WP_Filesystem();
				$wp_filesystem->delete( $uploads . '/' . $folder, true );
			}
		}

		flush_hub_caches();
		wp_send_json_success( state() );
	}

	if ( 'state' === $op ) {
		$state = state();
		foreach ( array( 'demo_version', 'mu_version', 'health', 'tamper', 'sha_files', 'yanked', 'yank_reason', 'abandoned', 'requires_php' ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				$state[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}
		update_option( STATE_KEY, $state, false );
		flush_hub_caches();
		wp_send_json_success( $state );
	}

	if ( 'counts' === $op ) {
		$counts = get_option( COUNT_KEY, array() );
		wp_send_json_success( is_array( $counts ) ? $counts : array() );
	}

	wp_send_json_error( 'unknown op', 400 );
}
add_action( 'wp_ajax_plugin_hub_e2e', __NAMESPACE__ . '\ajax_control' );

// wp-env runs WordPress from a git checkout, and core never auto-updates a
// version-controlled site. Real sites are not checkouts, so let the tests see
// the same background updater a real site runs.
add_filter( 'automatic_updates_is_vcs_checkout', '__return_false' );
