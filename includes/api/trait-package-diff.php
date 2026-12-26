<?php
/**
 * File-level comparison of an installed plugin with another release.
 *
 * Part of PluginHub\API. The release package is downloaded (and checked
 * against its published SHA-256 when there is one) but never extracted: the
 * zip's central directory already holds the CRC-32 and size of every file,
 * which is compared with the files on disk.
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
 * Compare an installed plugin's files with a release package.
 *
 * @since 1.9.0
 */
trait API_Package_Diff {

	/**
	 * Most files listed for one side; larger plugins are refused.
	 *
	 * @var int
	 */
	private $maximum_diff_files = 5000;

	/**
	 * Compare the installed files of a catalog plugin with a release.
	 *
	 * @since 1.9.0
	 * @param string $repo_name Repository name.
	 * @param string $version   Release to compare with.
	 * @return array|\WP_Error {
	 *     @type string $from      Installed version.
	 *     @type string $to        Compared version.
	 *     @type bool   $verified  Whether the package matched a published SHA-256.
	 *     @type array  $added     Paths only in the release.
	 *     @type array  $removed   Paths only on disk.
	 *     @type array  $changed   Arrays of path, old_size, new_size.
	 *     @type int    $unchanged Number of identical files.
	 * }
	 */
	public function get_release_diff( $repo_name, $version ) {
		$version = ltrim( (string) $version, 'vV' );
		if ( ! $this->is_valid_repo_name( $repo_name ) || ! $this->is_valid_version( $version ) ) {
			return new \WP_Error( 'plugin_hub_invalid', __( 'Invalid plugin information.', 'plugin-hub' ) );
		}

		$repo = $this->get_catalog_repository( $repo_name );
		$file = $this->get_plugin_file( $repo_name );
		if ( ! $repo || ! $file ) {
			return new \WP_Error( 'plugin_hub_not_found', __( 'Plugin not found.', 'plugin-hub' ) );
		}

		$installed = $this->get_installed_plugin_version( $repo_name );
		$cache_key = 'plugin_hub_diff_' . md5( strtolower( $repo_name ) . '|' . $installed . '|' . $version );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$local = $this->list_local_files( trailingslashit( WP_PLUGIN_DIR ) . dirname( $file ) );
		if ( is_wp_error( $local ) ) {
			return $local;
		}

		$url = $this->get_github_release_download_url( $repo_name, $version );
		if ( ! $url || ! $this->is_github_url( $url ) ) {
			/* translators: %1$s: Repository name, %2$s: Version number */
			return new \WP_Error( 'plugin_hub_no_package', sprintf( __( 'Unable to fetch download URL for %1$s v%2$s. Please check the error log for more details.', 'plugin-hub' ), $repo_name, $version ) );
		}

		$expected = $this->get_expected_checksum( $repo, $version, $url );
		if ( '' !== $expected ) {
			$package = $this->download_and_verify( $url, $expected );
		} else {
			if ( ! function_exists( 'download_url' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$package = download_url( $url );
		}
		if ( is_wp_error( $package ) ) {
			return $package;
		}

		$remote = $this->list_package_files( $package );
		wp_delete_file( $package );
		if ( is_wp_error( $remote ) ) {
			return $remote;
		}

		$diff = array(
			'from'      => $installed,
			'to'        => $version,
			'verified'  => '' !== $expected,
			'added'     => array(),
			'removed'   => array(),
			'changed'   => array(),
			'unchanged' => 0,
		);

		foreach ( $remote as $path => $entry ) {
			if ( ! isset( $local[ $path ] ) ) {
				$diff['added'][] = $path;
			} elseif ( $local[ $path ]['crc'] !== $entry['crc'] || $local[ $path ]['size'] !== $entry['size'] ) {
				$diff['changed'][] = array(
					'path'     => $path,
					'old_size' => $local[ $path ]['size'],
					'new_size' => $entry['size'],
				);
			} else {
				++$diff['unchanged'];
			}
		}
		foreach ( array_keys( $local ) as $path ) {
			if ( ! isset( $remote[ $path ] ) ) {
				$diff['removed'][] = (string) $path;
			}
		}

		sort( $diff['added'] );
		sort( $diff['removed'] );
		usort(
			$diff['changed'],
			static function ( $a, $b ) {
				return strcmp( $a['path'], $b['path'] );
			}
		);

		set_transient( $cache_key, $diff, HOUR_IN_SECONDS );
		return $diff;
	}

	/**
	 * CRC-32 and size of every file in a plugin folder.
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  string $dir Plugin folder.
	 * @return array<string, array{crc: string, size: int}>|\WP_Error Relative path => entry.
	 */
	private function list_local_files( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return new \WP_Error( 'plugin_hub_not_found', __( 'Plugin not found.', 'plugin-hub' ) );
		}

		$files    = array();
		$base     = strlen( trailingslashit( wp_normalize_path( $dir ) ) );
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $iterator as $info ) {
			if ( ! $info->isFile() || $info->isLink() ) {
				continue;
			}
			if ( count( $files ) >= $this->maximum_diff_files ) {
				return new \WP_Error( 'plugin_hub_diff_too_large', __( 'The plugin has too many files to compare.', 'plugin-hub' ) );
			}
			$path           = substr( wp_normalize_path( $info->getPathname() ), $base );
			$files[ $path ] = array(
				'crc'  => (string) hash_file( 'crc32b', $info->getPathname() ),
				'size' => (int) $info->getSize(),
			);
		}

		return $files;
	}

	/**
	 * CRC-32 and size of every file in a plugin package, without the top folder.
	 *
	 * @since  1.9.0
	 * @access private
	 * @param  string $package Path of the zip.
	 * @return array<string, array{crc: string, size: int}>|\WP_Error Relative path => entry.
	 */
	private function list_package_files( $package ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'plugin_hub_no_zip', __( 'Comparing files needs the PHP zip extension.', 'plugin-hub' ) );
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $package ) ) {
			return new \WP_Error( 'plugin_hub_bad_package', __( 'The release package could not be read.', 'plugin-hub' ) );
		}

		$entries = array();
		$roots   = array();
		$count   = min( $zip->numFiles, $this->maximum_diff_files + 1 ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property.;
		for ( $i = 0; $i < $count; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! is_array( $stat ) || '/' === substr( $stat['name'], -1 ) || str_starts_with( $stat['name'], '__MACOSX/' ) ) {
				continue;
			}
			$name             = str_replace( '\\', '/', $stat['name'] );
			$entries[ $name ] = array(
				'crc'  => sprintf( '%08x', $stat['crc'] & 0xffffffff ),
				'size' => (int) $stat['size'],
			);
			$slash            = strpos( $name, '/' );
			$roots[ false === $slash ? '' : substr( $name, 0, $slash + 1 ) ] = true;
		}
		$too_many = $zip->numFiles > $this->maximum_diff_files; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property.
		$zip->close();

		if ( $too_many ) {
			return new \WP_Error( 'plugin_hub_diff_too_large', __( 'The plugin has too many files to compare.', 'plugin-hub' ) );
		}

		// Packages hold one top folder (the plugin slug, or GitHub's "org-repo-sha").
		$prefix = 1 === count( $roots ) ? (string) array_key_first( $roots ) : '';
		$files  = array();
		foreach ( $entries as $name => $entry ) {
			$path = substr( $name, strlen( $prefix ) );
			if ( '' === $path || str_contains( $path, '../' ) ) {
				continue;
			}
			$files[ $path ] = $entry;
		}

		return $files;
	}

	/**
	 * AJAX: compare the installed files with a release.
	 *
	 * @since 1.9.0
	 */
	public function ajax_get_release_diff() {
		check_ajax_referer( 'plugin-hub-nonce', 'nonce' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error( esc_html__( 'You do not have permission.', 'plugin-hub' ) );
		}

		$repo    = isset( $_POST['repo'] ) ? sanitize_text_field( wp_unslash( $_POST['repo'] ) ) : '';
		$version = isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';
		$diff    = $this->get_release_diff( $repo, $version );

		if ( is_wp_error( $diff ) ) {
			wp_send_json_error( esc_html( $diff->get_error_message() ) );
		}

		wp_send_json_success( $diff );
	}
}
