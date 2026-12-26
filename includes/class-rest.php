<?php
/**
 * REST API and Abilities API for Plugin Hub.
 *
 * Exposes the catalog plugins to remote tools (MainWP-style dashboards,
 * scripts, CI) under /wp-json/plugin-hub/v1, and, on WordPress 6.9 and newer,
 * as abilities that AI agents and MCP clients can discover and run.
 *
 * Every operation goes through the same API methods as the admin screen, so
 * checksums, backups, health checks, pins and the activity log apply.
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
 * REST routes and abilities.
 *
 * @since 1.9.0
 */
class Remote_API {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	const REST_NAMESPACE = 'plugin-hub/v1';

	/**
	 * Ability category slug.
	 *
	 * @var string
	 */
	const CATEGORY = 'plugin-hub';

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
	 * Register the REST routes and abilities.
	 */
	public function register_hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	// -------------------------------------------------------------------------
	// Operations shared by REST and abilities
	// -------------------------------------------------------------------------

	/**
	 * Catalog entry by repository name.
	 *
	 * @param string $name Repository name.
	 * @return array|\WP_Error
	 */
	private function find( $name ) {
		foreach ( $this->api->get_org_repos() as $repo ) {
			if ( isset( $repo['name'] ) && 0 === strcasecmp( $repo['name'], (string) $name ) ) {
				return $repo;
			}
		}

		return new \WP_Error( 'plugin_hub_not_found', __( 'The plugin is not in the Open WP Club catalog.', 'plugin-hub' ), array( 'status' => 404 ) );
	}

	/**
	 * Public description of a catalog plugin.
	 *
	 * @param array $repo Catalog entry.
	 * @return array
	 */
	public function describe( array $repo ) {
		$name       = $repo['name'];
		$installed  = $this->api->is_plugin_installed( $name );
		$version    = $installed ? $this->api->get_installed_plugin_version( $name ) : null;
		$file       = $installed ? $this->api->get_plugin_file( $name ) : '';
		$withdrawn  = $installed ? $this->api->get_withdrawn_reason( $repo, (string) $version ) : null;
		$abandoned  = isset( $repo['abandoned'] ) && false !== $repo['abandoned'];
		$autoupdate = (array) get_option( 'plugin_hub_autoupdate_plugins', array() );

		return array(
			'repo'                  => $name,
			'name'                  => '' !== (string) ( $repo['display_name'] ?? '' ) ? $repo['display_name'] : $name,
			'description'           => (string) ( $repo['description'] ?? '' ),
			'repo_url'              => (string) ( $repo['repo_url'] ?? '' ),
			'latest'                => ! empty( $repo['available'] ) ? (string) $repo['version'] : null,
			'installed'             => $installed,
			'version'               => $version,
			'active'                => $installed && $this->api->is_plugin_active( $name ),
			'network_active'        => $installed && is_multisite() && $file && function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $file ),
			'update_available'      => $installed && $this->api->is_update_available( $repo, (string) $version ),
			'update_allowed'        => $installed && $this->api->is_update_allowed( $repo, (string) $version ),
			'update_blocked_reason' => $installed ? $this->api->get_update_block_reason( $repo, (string) $version ) : '',
			'compatibility_issues'  => $this->api->get_compatibility_issues( $repo ),
			'pin'                   => $installed ? $this->api->get_pin( $name ) : '',
			'autoupdate'            => in_array( $name, $autoupdate, true ),
			'withdrawn'             => null !== $withdrawn,
			'withdrawn_reason'      => (string) $withdrawn,
			'abandoned'             => $abandoned,
			'abandoned_note'        => $abandoned ? (string) $repo['abandoned'] : '',
			'replaced_by'           => (string) ( $repo['replaced_by'] ?? '' ),
		);
	}

	/**
	 * All catalog plugins.
	 *
	 * @return array
	 */
	public function list_plugins() {
		$result = array();
		foreach ( $this->api->get_org_repos() as $repo ) {
			if ( ! empty( $repo['name'] ) ) {
				$result[] = $this->describe( $repo );
			}
		}
		return $result;
	}

	/**
	 * One catalog plugin.
	 *
	 * @param string $name Repository name.
	 * @return array|\WP_Error
	 */
	public function get_plugin( $name ) {
		$repo = $this->find( $name );
		return is_wp_error( $repo ) ? $repo : $this->describe( $repo );
	}

	/**
	 * Run an operation and describe the plugin afterwards.
	 *
	 * @param string $op      install, update, rollback, activate, deactivate or pin.
	 * @param string $name    Repository name.
	 * @param array  $options version, network, pin.
	 * @return array|\WP_Error
	 */
	public function run( $op, $name, array $options = array() ) {
		$repo = $this->find( $name );
		if ( is_wp_error( $repo ) ) {
			return $repo;
		}
		$name    = $repo['name'];
		$network = ! empty( $options['network'] );

		switch ( $op ) {
			case 'install':
				$result = $this->api->install_plugin( $name, (string) $repo['version'], true );
				break;
			case 'update':
				$installed = $this->api->get_installed_plugin_version( $name );
				if ( ! $this->api->is_plugin_installed( $name ) ) {
					$result = new \WP_Error( 'plugin_hub_not_installed', __( 'The plugin is not installed.', 'plugin-hub' ) );
				} elseif ( ! $this->api->is_update_available( $repo, $installed ) ) {
					$result = new \WP_Error( 'plugin_hub_current', __( 'The installed plugin is already at this version or newer.', 'plugin-hub' ) );
				} elseif ( ! $this->api->is_update_allowed( $repo, $installed ) ) {
					$result = new \WP_Error( 'plugin_hub_update_blocked', $this->api->get_update_block_reason( $repo, $installed ) );
				} else {
					$result = $this->api->update_plugin( $name, (string) $repo['version'], false, true );
				}
				break;
			case 'rollback':
				$result = $this->api->update_plugin( $name, (string) ( $options['version'] ?? '' ), true, true );
				break;
			case 'activate':
				$result = $this->api->activate_plugin_by_repo( $name, $network );
				break;
			case 'deactivate':
				$result = $this->api->deactivate_plugin_by_repo( $name, $network, ! empty( $options['force'] ) );
				break;
			case 'pin':
				$result = $this->api->set_pin( $name, (string) ( $options['pin'] ?? '' ) );
				break;
			default:
				$result = new \WP_Error( 'plugin_hub_invalid', __( 'Invalid plugin information.', 'plugin-hub' ) );
		}

		if ( is_wp_error( $result ) ) {
			return $this->with_status( $result );
		}

		return $this->describe( $repo );
	}

	/**
	 * Compare the installed files with a release.
	 *
	 * @param string $name    Repository name.
	 * @param string $version Release; the catalog version when empty.
	 * @return array|\WP_Error
	 */
	public function diff( $name, $version = '' ) {
		$repo = $this->find( $name );
		if ( is_wp_error( $repo ) ) {
			return $repo;
		}
		$diff = $this->api->get_release_diff( $repo['name'], '' !== (string) $version ? (string) $version : (string) $repo['version'] );
		return is_wp_error( $diff ) ? $this->with_status( $diff ) : $diff;
	}

	/**
	 * Add an HTTP status to an operation error.
	 *
	 * @param \WP_Error $error Error.
	 * @return \WP_Error
	 */
	private function with_status( \WP_Error $error ) {
		$code = (string) $error->get_error_code();
		if ( in_array( $code, array( 'plugin_hub_not_found', 'plugin_hub_untrusted' ), true ) ) {
			$status = 404;
		} elseif ( 0 === strpos( $code, 'plugin_hub_invalid' ) ) {
			$status = 400;
		} else {
			$status = 409;
		}
		$data = $error->get_error_data();
		$error->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'status' => $status ) ) );
		return $error;
	}

	/**
	 * Capability an operation needs.
	 *
	 * @param string $op      Operation.
	 * @param bool   $network Network-wide (de)activation.
	 * @return bool
	 */
	public function can( $op, $network = false ) {
		switch ( $op ) {
			case 'read':
			case 'update':
			case 'rollback':
			case 'pin':
			case 'diff':
				return current_user_can( 'update_plugins' );
			case 'install':
				return current_user_can( 'install_plugins' );
			case 'activate':
			case 'deactivate':
				return $network ? current_user_can( 'manage_network_plugins' ) : current_user_can( 'activate_plugins' );
		}
		return false;
	}

	// -------------------------------------------------------------------------
	// REST
	// -------------------------------------------------------------------------

	/**
	 * Register the REST routes.
	 */
	public function register_routes() {
		$repo_arg = array(
			'type'     => 'string',
			'pattern'  => '^[A-Za-z0-9._-]+$',
			'required' => true,
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/plugins',
			array(
				'methods'             => 'GET',
				'callback'            => function () {
					return rest_ensure_response( $this->list_plugins() );
				},
				'permission_callback' => function () {
					return $this->can( 'read' );
				},
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/plugins/(?P<repo>[A-Za-z0-9._-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => function ( $request ) {
					return rest_ensure_response( $this->get_plugin( $request['repo'] ) );
				},
				'permission_callback' => function () {
					return $this->can( 'read' );
				},
				'args'                => array( 'repo' => $repo_arg ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/plugins/(?P<repo>[A-Za-z0-9._-]+)/diff',
			array(
				'methods'             => 'GET',
				'callback'            => function ( $request ) {
					return rest_ensure_response( $this->diff( $request['repo'], (string) $request['version'] ) );
				},
				'permission_callback' => function () {
					return $this->can( 'diff' );
				},
				'args'                => array(
					'repo'    => $repo_arg,
					'version' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		$operations = array(
			'install'    => array(),
			'update'     => array(),
			'rollback'   => array(
				'version' => array(
					'type'     => 'string',
					'required' => true,
				),
			),
			'activate'   => array(
				'network' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			),
			'deactivate' => array(
				'network' => array(
					'type'    => 'boolean',
					'default' => false,
				),
				'force'   => array(
					'type'    => 'boolean',
					'default' => false,
				),
			),
			'pin'        => array(
				'pin' => array(
					'type'     => 'string',
					'required' => true,
				),
			),
		);

		foreach ( $operations as $op => $args ) {
			register_rest_route(
				self::REST_NAMESPACE,
				'/plugins/(?P<repo>[A-Za-z0-9._-]+)/' . $op,
				array(
					'methods'             => 'POST',
					'callback'            => function ( $request ) use ( $op ) {
						return rest_ensure_response(
							$this->run(
								$op,
								$request['repo'],
								array(
									'version' => (string) $request['version'],
									'network' => (bool) $request['network'],
									'force'   => (bool) $request['force'],
									'pin'     => (string) $request['pin'],
								)
							)
						);
					},
					'permission_callback' => function ( $request ) use ( $op ) {
						return $this->can( $op, (bool) $request['network'] );
					},
					'args'                => array_merge( array( 'repo' => $repo_arg ), $args ),
				)
			);
		}
	}

	// -------------------------------------------------------------------------
	// Abilities (WordPress 6.9+)
	// -------------------------------------------------------------------------

	/**
	 * Register the ability category.
	 */
	public function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Plugin Hub', 'plugin-hub' ),
				'description' => __( 'Install, update and roll back Open WP Club plugins.', 'plugin-hub' ),
			)
		);
	}

	/**
	 * JSON Schema of a described plugin.
	 *
	 * @return array
	 */
	private function plugin_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'repo'                  => array( 'type' => 'string' ),
				'name'                  => array( 'type' => 'string' ),
				'description'           => array( 'type' => 'string' ),
				'repo_url'              => array( 'type' => 'string' ),
				'latest'                => array( 'type' => array( 'string', 'null' ) ),
				'installed'             => array( 'type' => 'boolean' ),
				'version'               => array( 'type' => array( 'string', 'null' ) ),
				'active'                => array( 'type' => 'boolean' ),
				'network_active'        => array( 'type' => 'boolean' ),
				'update_available'      => array( 'type' => 'boolean' ),
				'update_allowed'        => array( 'type' => 'boolean' ),
				'update_blocked_reason' => array( 'type' => 'string' ),
				'compatibility_issues'  => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'pin'                   => array( 'type' => 'string' ),
				'autoupdate'            => array( 'type' => 'boolean' ),
				'withdrawn'             => array( 'type' => 'boolean' ),
				'withdrawn_reason'      => array( 'type' => 'string' ),
				'abandoned'             => array( 'type' => 'boolean' ),
				'abandoned_note'        => array( 'type' => 'string' ),
				'replaced_by'           => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Input schema with a required repository and optional extra properties.
	 *
	 * @param array $extra    Extra properties.
	 * @param array $required Extra required properties.
	 * @return array
	 */
	private function repo_input( array $extra = array(), array $required = array() ) {
		return array(
			'type'                 => 'object',
			'properties'           => array_merge(
				array(
					'repo' => array(
						'type'        => 'string',
						'description' => __( 'Repository name of the plugin, as listed by plugin-hub/list-plugins.', 'plugin-hub' ),
						'pattern'     => '^[A-Za-z0-9._-]+$',
					),
				),
				$extra
			),
			'required'             => array_merge( array( 'repo' ), $required ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Register the abilities.
	 */
	public function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$plugin  = $this->plugin_schema();
		$version = array(
			'type'        => 'string',
			'description' => __( 'Release version, such as 1.2.0.', 'plugin-hub' ),
		);

		$abilities = array(
			'list-plugins'    => array(
				'label'       => __( 'List Open WP Club plugins', 'plugin-hub' ),
				'description' => __( 'Lists the plugins of the Open WP Club catalog with their installed version, available update, pin, auto-update setting and catalog warnings.', 'plugin-hub' ),
				'output'      => array(
					'type'  => 'array',
					'items' => $plugin,
				),
				'annotations' => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'can'         => 'read',
				'execute'     => function () {
					return $this->list_plugins();
				},
			),
			'get-plugin'      => array(
				'label'       => __( 'Get an Open WP Club plugin', 'plugin-hub' ),
				'description' => __( 'Returns the state of one catalog plugin.', 'plugin-hub' ),
				'input'       => $this->repo_input(),
				'output'      => $plugin,
				'annotations' => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'can'         => 'read',
				'execute'     => function ( $input ) {
					return $this->get_plugin( $input['repo'] );
				},
			),
			'compare-release' => array(
				'label'       => __( 'Compare plugin files with a release', 'plugin-hub' ),
				'description' => __( 'Downloads a release package and lists the files it would add, change or remove compared with the installed plugin. Nothing is installed.', 'plugin-hub' ),
				'input'       => $this->repo_input( array( 'version' => $version ) ),
				'output'      => array( 'type' => 'object' ),
				'annotations' => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'can'         => 'diff',
				'execute'     => function ( $input ) {
					return $this->diff( $input['repo'], (string) ( $input['version'] ?? '' ) );
				},
			),
			'install-plugin'  => array(
				'label'       => __( 'Install an Open WP Club plugin', 'plugin-hub' ),
				'description' => __( 'Installs the current catalog release of a plugin after verifying its checksum. The plugin is not activated.', 'plugin-hub' ),
				'input'       => $this->repo_input(),
				'output'      => $plugin,
				'annotations' => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
				'can'         => 'install',
				'execute'     => function ( $input ) {
					return $this->run( 'install', $input['repo'] );
				},
			),
			'update-plugin'   => array(
				'label'       => __( 'Update an Open WP Club plugin', 'plugin-hub' ),
				'description' => __( 'Updates a plugin to its current catalog release. Makes a backup first, checks the site afterwards and restores the backup when the site breaks. Respects version pins and compatibility.', 'plugin-hub' ),
				'input'       => $this->repo_input(),
				'output'      => $plugin,
				'annotations' => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
				'can'         => 'update',
				'execute'     => function ( $input ) {
					return $this->run( 'update', $input['repo'] );
				},
			),
			'rollback-plugin' => array(
				'label'       => __( 'Roll back an Open WP Club plugin', 'plugin-hub' ),
				'description' => __( 'Replaces the installed plugin with an older release. Makes a backup first.', 'plugin-hub' ),
				'input'       => $this->repo_input( array( 'version' => $version ), array( 'version' ) ),
				'output'      => $plugin,
				'annotations' => array(
					'readonly'    => false,
					'destructive' => true,
					'idempotent'  => true,
				),
				'can'         => 'rollback',
				'execute'     => function ( $input ) {
					return $this->run( 'rollback', $input['repo'], array( 'version' => (string) $input['version'] ) );
				},
			),
		);

		foreach ( $abilities as $name => $ability ) {
			$args = array(
				'label'               => $ability['label'],
				'description'         => $ability['description'],
				'category'            => self::CATEGORY,
				'output_schema'       => $ability['output'],
				'execute_callback'    => $ability['execute'],
				'permission_callback' => function () use ( $ability ) {
					return $this->can( $ability['can'] );
				},
				'meta'                => array(
					'annotations'  => $ability['annotations'],
					'show_in_rest' => true,
				),
			);
			if ( isset( $ability['input'] ) ) {
				$args['input_schema'] = $ability['input'];
			}
			wp_register_ability( 'plugin-hub/' . $name, $args );
		}
	}
}
