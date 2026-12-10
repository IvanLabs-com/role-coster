<?php
/**
 * Role and capability management with safety rails.
 *
 * @package RoleCoster
 */

namespace RoleCoster;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Thin, validated wrapper around WP_Roles.
 *
 * Every mutating method returns true or a WP_Error, so the dashboard and
 * WP-CLI can share the same rules and show the same messages.
 */
class Roles {

	/**
	 * Capabilities the administrator role must never lose through this plugin.
	 */
	const PROTECTED_ADMIN_CAPS = array(
		'manage_options',
		'activate_plugins',
		'list_users',
		'edit_users',
		'promote_users',
		'create_users',
		'delete_users',
		'read',
	);

	/**
	 * Capability names that have a special meaning inside WordPress.
	 */
	const RESERVED_CAPS = array( 'do_not_allow', 'exist' );

	/**
	 * Capability reference, for the names WordPress and post types use even
	 * when no role holds them yet.
	 *
	 * @var Capabilities
	 */
	private $capabilities;

	/**
	 * Constructor.
	 *
	 * @param Capabilities $capabilities Capability reference.
	 */
	public function __construct( Capabilities $capabilities ) {
		$this->capabilities = $capabilities;
	}

	/**
	 * Every capability name in use or documented on this site: those any role
	 * holds, plus WordPress's own and those of each registered post type.
	 *
	 * @return array<string, true> Capability name => true, for quick lookups.
	 */
	public function cap_names() {
		return array_fill_keys( array_merge( $this->known_caps(), $this->capabilities->documented() ), true );
	}

	/**
	 * All roles with their display name, capabilities and user count.
	 *
	 * @return array<string, array{slug: string, name: string, caps: string[], users: int, builtin: bool}>
	 */
	public function all() {
		$counts = count_users();
		$out    = array();

		foreach ( wp_roles()->roles as $slug => $role ) {
			$caps = array_keys( array_filter( $role['capabilities'] ) );
			sort( $caps );

			$out[ $slug ] = array(
				'slug'    => $slug,
				'name'    => translate_user_role( $role['name'] ),
				'caps'    => $caps,
				'users'   => isset( $counts['avail_roles'][ $slug ] ) ? (int) $counts['avail_roles'][ $slug ] : 0,
				'builtin' => $this->is_builtin( $slug ),
			);
		}

		return $out;
	}

	/**
	 * Whether a role exists.
	 *
	 * @param string $slug Role slug.
	 * @return bool
	 */
	public function exists( $slug ) {
		return wp_roles()->is_role( $slug );
	}

	/**
	 * Whether a role ships with WordPress.
	 *
	 * @param string $slug Role slug.
	 * @return bool
	 */
	public function is_builtin( $slug ) {
		return in_array( $slug, array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' ), true );
	}

	/**
	 * Every capability name known to the site, across all roles.
	 *
	 * @return string[]
	 */
	public function known_caps() {
		$caps = array();

		foreach ( wp_roles()->roles as $role ) {
			$caps += $role['capabilities'];
		}

		$caps = array_keys( $caps );
		sort( $caps );

		return $caps;
	}

	/**
	 * Create a role, optionally copying capabilities from another one.
	 *
	 * @param string $slug  Role slug.
	 * @param string $name  Display name.
	 * @param string $clone Optional role slug to copy capabilities from.
	 * @return true|WP_Error
	 */
	public function create( $slug, $name, $clone = '' ) {
		$slug = sanitize_key( $slug );
		$name = sanitize_text_field( $name );

		if ( '' === $slug || '' === $name ) {
			return new WP_Error( 'rolecoster_invalid_role', __( 'A role needs both a slug and a name.', 'role-coster' ) );
		}

		if ( $this->exists( $slug ) ) {
			/* translators: %s: role slug. */
			return new WP_Error( 'rolecoster_role_exists', sprintf( __( 'The role "%s" already exists.', 'role-coster' ), $slug ) );
		}

		// WordPress merges a user's role slugs into their capabilities, so a role
		// called "manage_options" would hand that capability to everyone in it.
		if ( isset( $this->cap_names()[ $slug ] ) || in_array( $slug, self::RESERVED_CAPS, true ) ) {
			return new WP_Error(
				'rolecoster_role_is_cap',
				/* translators: %s: role slug. */
				sprintf( __( '"%s" is already the name of a capability. A role with that slug would give the capability to everyone in it, so choose another slug.', 'role-coster' ), $slug )
			);
		}

		$caps = array( 'read' => true );

		if ( '' !== $clone ) {
			$source = get_role( sanitize_key( $clone ) );

			if ( ! $source ) {
				/* translators: %s: role slug. */
				return new WP_Error( 'rolecoster_no_role', sprintf( __( 'The role "%s" does not exist.', 'role-coster' ), $clone ) );
			}

			$caps = $source->capabilities;
		}

		if ( ! add_role( $slug, $name, $caps ) ) {
			return new WP_Error( 'rolecoster_create_failed', __( 'WordPress could not create the role.', 'role-coster' ) );
		}

		return true;
	}

	/**
	 * Change a role's display name. The slug never changes, because users and
	 * access rules are tied to it.
	 *
	 * @param string $slug Role slug.
	 * @param string $name New display name.
	 * @return true|WP_Error
	 */
	public function rename( $slug, $name ) {
		$slug = sanitize_key( $slug );
		$name = sanitize_text_field( $name );

		if ( ! $this->exists( $slug ) ) {
			/* translators: %s: role slug. */
			return new WP_Error( 'rolecoster_no_role', sprintf( __( 'The role "%s" does not exist.', 'role-coster' ), $slug ) );
		}

		if ( '' === $name ) {
			return new WP_Error( 'rolecoster_invalid_role', __( 'A role needs a name.', 'role-coster' ) );
		}

		// WordPress has no rename function; the name lives in the stored roles array.
		$wp_roles                        = wp_roles();
		$wp_roles->roles[ $slug ]['name'] = $name;
		$wp_roles->role_names[ $slug ]    = $name;

		if ( $wp_roles->use_db ) {
			update_option( $wp_roles->role_key, $wp_roles->roles );
		}

		return true;
	}

	/**
	 * Put a built-in role back to the capabilities WordPress ships with.
	 *
	 * WordPress can only rebuild all default roles at once, and doing so would
	 * also hand back capabilities deliberately removed from the other built-in
	 * roles. So every role is remembered first and only the requested one is
	 * taken from the rebuilt set.
	 *
	 * @param string $slug Built-in role slug.
	 * @return true|WP_Error
	 */
	public function reset( $slug ) {
		$slug = sanitize_key( $slug );

		if ( ! $this->is_builtin( $slug ) ) {
			return new WP_Error( 'rolecoster_not_builtin', __( 'Only the roles that come with WordPress can be reset. A custom role has no default to go back to.', 'role-coster' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/schema.php';

		$wp_roles = wp_roles();
		$snapshot = $wp_roles->roles;

		remove_role( $slug );
		populate_roles();

		$rebuilt = wp_roles()->roles;

		if ( empty( $rebuilt[ $slug ] ) ) {
			return new WP_Error( 'rolecoster_reset_failed', __( 'WordPress could not rebuild that role.', 'role-coster' ) );
		}

		$snapshot[ $slug ] = $rebuilt[ $slug ];

		update_option( $wp_roles->role_key, $snapshot );
		$wp_roles->for_site();

		return true;
	}

	/**
	 * Delete a role and move its users to another role first.
	 *
	 * WordPress's own remove_role() leaves users holding a role that no longer
	 * exists, so reassignment is mandatory here.
	 *
	 * @param string $slug     Role to delete.
	 * @param string $reassign Role its users move to. Defaults to the site's default role.
	 * @return true|WP_Error
	 */
	public function delete( $slug, $reassign = '' ) {
		$slug     = sanitize_key( $slug );
		$reassign = '' === $reassign ? (string) get_option( 'default_role', 'subscriber' ) : sanitize_key( $reassign );

		if ( ! $this->exists( $slug ) ) {
			/* translators: %s: role slug. */
			return new WP_Error( 'rolecoster_no_role', sprintf( __( 'The role "%s" does not exist.', 'role-coster' ), $slug ) );
		}

		if ( 'administrator' === $slug ) {
			return new WP_Error( 'rolecoster_protected', __( 'The administrator role cannot be deleted.', 'role-coster' ) );
		}

		if ( get_option( 'default_role' ) === $slug ) {
			return new WP_Error( 'rolecoster_protected', __( 'This is the default role for new users. Pick another default under Settings > General first.', 'role-coster' ) );
		}

		if ( $reassign === $slug || ! $this->exists( $reassign ) ) {
			/* translators: %s: role slug. */
			return new WP_Error( 'rolecoster_bad_reassign', sprintf( __( 'Users cannot be moved to the role "%s".', 'role-coster' ), $reassign ) );
		}

		$user_ids = get_users(
			array(
				'role'   => $slug,
				'fields' => 'ID',
			)
		);

		foreach ( $user_ids as $user_id ) {
			$user = get_userdata( (int) $user_id );
			$user->remove_role( $slug );

			if ( empty( $user->roles ) ) {
				$user->add_role( $reassign );
			}
		}

		remove_role( $slug );

		/**
		 * Fires after a role has been deleted.
		 *
		 * @param string $slug     Deleted role.
		 * @param string $reassign Role its users were moved to.
		 */
		do_action( 'rolecoster_role_deleted', $slug, $reassign );

		return true;
	}

	/**
	 * Grant capabilities to a role.
	 *
	 * @param string   $slug Role slug.
	 * @param string[] $caps Capability names.
	 * @return true|WP_Error
	 */
	public function add_caps( $slug, array $caps ) {
		$role = get_role( sanitize_key( $slug ) );

		if ( ! $role ) {
			/* translators: %s: role slug. */
			return new WP_Error( 'rolecoster_no_role', sprintf( __( 'The role "%s" does not exist.', 'role-coster' ), $slug ) );
		}

		$caps = $this->clean_caps( $caps );

		if ( is_wp_error( $caps ) ) {
			return $caps;
		}

		foreach ( $caps as $cap ) {
			// WordPress counts a user's role slugs as capabilities too, so a
			// capability called "administrator" would pass role checks in plugins.
			if ( $this->exists( $cap ) ) {
				return new WP_Error(
					'rolecoster_cap_is_role',
					/* translators: %s: capability name. */
					sprintf( __( '"%s" is the name of a role. A capability with that name would make WordPress treat everyone who has it as holding that role.', 'role-coster' ), $cap )
				);
			}
		}

		foreach ( $caps as $cap ) {
			$role->add_cap( $cap );
		}

		return true;
	}

	/**
	 * Remove capabilities from a role.
	 *
	 * @param string   $slug Role slug.
	 * @param string[] $caps Capability names.
	 * @return true|WP_Error
	 */
	public function remove_caps( $slug, array $caps ) {
		$slug = sanitize_key( $slug );
		$role = get_role( $slug );

		if ( ! $role ) {
			/* translators: %s: role slug. */
			return new WP_Error( 'rolecoster_no_role', sprintf( __( 'The role "%s" does not exist.', 'role-coster' ), $slug ) );
		}

		$caps = $this->clean_caps( $caps );

		if ( is_wp_error( $caps ) ) {
			return $caps;
		}

		if ( 'administrator' === $slug ) {
			$blocked = array_intersect( $caps, self::PROTECTED_ADMIN_CAPS );

			if ( $blocked ) {
				return new WP_Error(
					'rolecoster_protected',
					/* translators: %s: comma-separated capability names. */
					sprintf( __( 'Administrators must keep: %s. Removing these could lock everyone out.', 'role-coster' ), implode( ', ', $blocked ) )
				);
			}
		}

		foreach ( $caps as $cap ) {
			$role->remove_cap( $cap );
		}

		return true;
	}

	/**
	 * Replace a role's capabilities with exactly the given set.
	 *
	 * @param string   $slug Role slug.
	 * @param string[] $caps The full set of capabilities the role should have.
	 * @return true|WP_Error
	 */
	public function set_caps( $slug, array $caps ) {
		$role = get_role( sanitize_key( $slug ) );

		if ( ! $role ) {
			/* translators: %s: role slug. */
			return new WP_Error( 'rolecoster_no_role', sprintf( __( 'The role "%s" does not exist.', 'role-coster' ), $slug ) );
		}

		$caps = $this->clean_caps( $caps );

		if ( is_wp_error( $caps ) ) {
			return $caps;
		}

		$current = array_keys( array_filter( $role->capabilities ) );
		$removed = $this->remove_caps( $slug, array_values( array_diff( $current, $caps ) ) );

		if ( is_wp_error( $removed ) ) {
			return $removed;
		}

		return $this->add_caps( $slug, array_values( array_diff( $caps, $current ) ) );
	}

	/**
	 * Normalise and validate a list of capability names.
	 *
	 * A name that already exists on the site is kept exactly as it is, even if
	 * it has capitals or spaces: some plugins register names like "NextGEN
	 * Manage gallery", and rewriting those would make them impossible to remove.
	 * Only genuinely new names are turned into lowercase keys.
	 *
	 * @param string[] $caps Raw capability names.
	 * @return string[]|WP_Error
	 */
	private function clean_caps( array $caps ) {
		$clean = array();
		$known = $this->cap_names();

		foreach ( $caps as $cap ) {
			$raw = trim( (string) $cap );

			if ( isset( $known[ $raw ] ) && ! in_array( $raw, self::RESERVED_CAPS, true ) ) {
				$clean[] = $raw;
				continue;
			}

			// "View Reports" becomes view_reports rather than viewreports.
			$key = sanitize_key( preg_replace( '/\s+/', '_', $raw ) );

			if ( '' === $key ) {
				continue;
			}

			if ( in_array( $key, self::RESERVED_CAPS, true ) ) {
				/* translators: %s: capability name. */
				return new WP_Error( 'rolecoster_reserved_cap', sprintf( __( '"%s" is reserved by WordPress and cannot be assigned.', 'role-coster' ), $key ) );
			}

			$clean[] = $key;
		}

		return array_values( array_unique( $clean ) );
	}
}
