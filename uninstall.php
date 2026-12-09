<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Access rules are removed. Roles and capabilities are left untouched on
 * purpose: users are assigned to them, and silently removing a role would
 * leave those users without any access.
 *
 * @package RoleCoster
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'rolecoster_scopes' );
