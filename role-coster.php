<?php
/**
 * Plugin Name:       Role-Coster
 * Plugin URI:        https://ivanlabs.com/wordpress/role-coster/
 * Description:       Manage roles and capabilities, and limit a role or a single user to specific pages or posts. Works from the dashboard and from WP-CLI.
 * Version:           1.0.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Ivan Popov
 * Author URI:        https://ivanlabs.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       role-coster
 *
 * @package RoleCoster
 */

namespace RoleCoster;

defined( 'ABSPATH' ) || exit;

const VERSION     = '1.0.2';
const PLUGIN_FILE = __FILE__;

require_once __DIR__ . '/includes/class-roles.php';
require_once __DIR__ . '/includes/class-scopes.php';
require_once __DIR__ . '/includes/class-enforcer.php';
require_once __DIR__ . '/includes/class-capabilities.php';
require_once __DIR__ . '/includes/class-portability.php';

/**
 * Shared service instances.
 *
 * @return array{roles: Roles, scopes: Scopes, enforcer: Enforcer, capabilities: Capabilities, portability: Portability}
 */
function services() {
	static $services = null;

	if ( null === $services ) {
		$capabilities = new Capabilities();
		$roles        = new Roles( $capabilities );
		$scopes       = new Scopes();
		$services     = array(
			'roles'        => $roles,
			'scopes'       => $scopes,
			'enforcer'     => new Enforcer( $scopes ),
			'capabilities' => $capabilities,
			'portability'  => new Portability( $roles, $scopes ),
		);
	}

	return $services;
}

/**
 * Wire everything up.
 */
function boot() {
	$services = services();
	$services['scopes']->register();
	$services['enforcer']->register();

	add_action(
		'rest_api_init',
		static function () {
			require_once __DIR__ . '/includes/class-admin.php';
			Admin::register_rest();
		}
	);

	if ( is_admin() ) {
		require_once __DIR__ . '/includes/class-admin.php';
		( new Admin( $services['roles'], $services['scopes'], $services['capabilities'], $services['enforcer'], $services['portability'] ) )->register();
	}

	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once __DIR__ . '/includes/class-cli.php';
		CLI::register( $services['roles'], $services['scopes'], $services['enforcer'], $services['capabilities'], $services['portability'] );
	}
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\boot' );
