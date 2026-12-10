<?php
/**
 * Storage and resolution of content access rules ("scopes").
 *
 * @package RoleCoster
 */

namespace RoleCoster;

use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * A scope says which posts a subject may work on.
 *
 * Subjects are "role:<slug>" or "user:<id>". A scope looks like:
 *
 *     array(
 *         'post_ids' => int[],    // Posts the subject is explicitly allowed to work on.
 *         'children' => bool,     // Also cover child pages of those posts.
 *         'actions'  => string[], // Any of: edit, publish, delete.
 *         'lockdown' => bool,     // Deny all other content ("...and nothing else").
 *         'expires'  => int,      // UTC timestamp after which the listed posts are no longer granted. 0 = never.
 *     )
 *
 * All scopes live in one autoloaded option, so checking them costs no queries.
 *
 * When several rules apply to one user (their own, plus one per role), they
 * are combined into an "effective scope": the canonical keys above, plus
 * 'parts' (the individual rules still in force, each keeping its own actions)
 * and 'expired' (post IDs whose access has run out).
 */
class Scopes {

	const OPTION  = 'rolecoster_scopes';
	const ACTIONS = array( 'edit', 'publish', 'delete' );

	/**
	 * Effective scope per user ID, for this request.
	 *
	 * @var array<int, array|null>
	 */
	private $resolved = array();

	/**
	 * Hook up housekeeping.
	 */
	public function register() {
		add_action( 'deleted_user', array( $this, 'on_user_deleted' ) );
		add_action( 'deleted_post', array( $this, 'on_post_deleted' ) );
		add_action( 'rolecoster_role_deleted', array( $this, 'on_role_deleted' ) );
		add_action( 'set_user_role', array( $this, 'flush' ) );
		add_action( 'add_user_role', array( $this, 'flush' ) );
		add_action( 'remove_user_role', array( $this, 'flush' ) );
		add_action( 'switch_blog', array( $this, 'flush' ) );
	}

	/**
	 * All stored scopes, keyed by subject.
	 *
	 * @return array<string, array>
	 */
	public function all() {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		foreach ( $stored as $subject => $scope ) {
			$stored[ $subject ] = $scope + array( 'expires' => 0 );
		}

		return $stored;
	}

	/**
	 * The scope stored for one subject.
	 *
	 * @param string $subject Subject key, e.g. "role:author".
	 * @return array|null
	 */
	public function get( $subject ) {
		$all = $this->all();

		return isset( $all[ $subject ] ) ? $all[ $subject ] : null;
	}

	/**
	 * Create or replace the scope of a subject.
	 *
	 * @param string $subject Subject key.
	 * @param array  $scope   Raw scope data.
	 * @return true|WP_Error
	 */
	public function set( $subject, array $scope ) {
		$parsed = $this->parse_subject( $subject );

		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$scope = $this->sanitize( $scope );

		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		if ( 'role:administrator' === $parsed['key'] && $scope['lockdown'] ) {
			return new WP_Error( 'rolecoster_protected', __( 'The administrator role cannot be locked down. It would lock every admin out of the site.', 'role-coster' ) );
		}

		$all                   = $this->all();
		$all[ $parsed['key'] ] = $scope;
		ksort( $all );

		update_option( self::OPTION, $all, true );
		$this->flush();

		return true;
	}

	/**
	 * Remove the scope of a subject.
	 *
	 * @param string $subject Subject key.
	 * @return bool Whether a scope was removed.
	 */
	public function delete( $subject ) {
		$all = $this->all();

		if ( ! isset( $all[ $subject ] ) ) {
			return false;
		}

		unset( $all[ $subject ] );
		update_option( self::OPTION, $all, true );
		$this->flush();

		return true;
	}

	/**
	 * Validate a subject string and split it into its parts.
	 *
	 * @param string $subject Raw subject, e.g. "role:author" or "user:12".
	 * @return array{type: string, id: string|int, key: string}|WP_Error
	 */
	public function parse_subject( $subject ) {
		$parts = explode( ':', (string) $subject, 2 );

		if ( 2 !== count( $parts ) ) {
			return new WP_Error( 'rolecoster_bad_subject', __( 'A subject looks like "role:author" or "user:12".', 'role-coster' ) );
		}

		list( $type, $id ) = $parts;

		if ( 'role' === $type ) {
			$id = sanitize_key( $id );

			if ( ! wp_roles()->is_role( $id ) ) {
				/* translators: %s: role slug. */
				return new WP_Error( 'rolecoster_no_role', sprintf( __( 'The role "%s" does not exist.', 'role-coster' ), $id ) );
			}
		} elseif ( 'user' === $type ) {
			$id = absint( $id );

			if ( ! $id || ! get_userdata( $id ) ) {
				return new WP_Error( 'rolecoster_no_user', __( 'That user does not exist.', 'role-coster' ) );
			}
		} else {
			return new WP_Error( 'rolecoster_bad_subject', __( 'A subject looks like "role:author" or "user:12".', 'role-coster' ) );
		}

		return array(
			'type' => $type,
			'id'   => $id,
			'key'  => $type . ':' . $id,
		);
	}

	/**
	 * Human-readable name for a subject key.
	 *
	 * @param string $subject Subject key.
	 * @return string
	 */
	public function label( $subject ) {
		list( $type, $id ) = array_pad( explode( ':', $subject, 2 ), 2, '' );

		if ( 'role' === $type ) {
			$names = wp_roles()->get_names();
			$name  = isset( $names[ $id ] ) ? translate_user_role( $names[ $id ] ) : $id;

			/* translators: %s: role name. */
			return sprintf( __( 'Role: %s', 'role-coster' ), $name );
		}

		$user = get_userdata( (int) $id );

		/* translators: %s: user display name or ID. */
		return sprintf( __( 'User: %s', 'role-coster' ), $user ? $user->display_name . ' (' . $user->user_login . ')' : '#' . $id );
	}

	/**
	 * Clean raw scope data into the canonical shape.
	 *
	 * @param array $scope Raw scope data.
	 * @return array|WP_Error
	 */
	public function sanitize( array $scope ) {
		$post_ids = isset( $scope['post_ids'] ) ? wp_parse_id_list( $scope['post_ids'] ) : array();
		$post_ids = array_values( array_filter( $post_ids ) );

		foreach ( $post_ids as $post_id ) {
			if ( ! get_post( $post_id ) ) {
				/* translators: %d: post ID. */
				return new WP_Error( 'rolecoster_no_post', sprintf( __( 'There is no post or page with ID %d.', 'role-coster' ), $post_id ) );
			}
		}

		$actions = isset( $scope['actions'] ) ? (array) $scope['actions'] : array( 'edit' );
		$actions = array_values( array_intersect( self::ACTIONS, array_map( 'sanitize_key', $actions ) ) );

		if ( ! $actions ) {
			$actions = array( 'edit' );
		}

		$expires = $this->parse_expiry( isset( $scope['expires'] ) ? $scope['expires'] : 0 );

		if ( is_wp_error( $expires ) ) {
			return $expires;
		}

		sort( $post_ids );

		return array(
			'post_ids' => $post_ids,
			'children' => ! empty( $scope['children'] ),
			'actions'  => $actions,
			'lockdown' => ! empty( $scope['lockdown'] ),
			'expires'  => $expires,
		);
	}

	/**
	 * Turn an expiry value into a UTC timestamp.
	 *
	 * An integer is an already-stored timestamp and passes through untouched, so
	 * re-saving an old rule never fails. A string is fresh input, read in the
	 * site's timezone, and must lie in the future. Relative forms such as
	 * "+2 weeks" or "friday 18:00" work too.
	 *
	 * @param int|string $value Timestamp, date string, "never" or empty.
	 * @return int|WP_Error 0 means "never expires".
	 */
	public function parse_expiry( $value ) {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}

		$value = trim( (string) $value );

		if ( '' === $value || 'never' === strtolower( $value ) ) {
			return 0;
		}

		$date = date_create_immutable( $value, wp_timezone() );

		if ( ! $date ) {
			return new WP_Error( 'rolecoster_bad_date', __( 'That expiry date could not be understood. Use a form like 2027-01-31 18:00.', 'role-coster' ) );
		}

		if ( $date->getTimestamp() <= time() ) {
			return new WP_Error( 'rolecoster_past_date', __( 'That expiry date is in the past. Pick a future date, or clear it.', 'role-coster' ) );
		}

		return $date->getTimestamp();
	}

	/**
	 * Whether a rule's access has run out.
	 *
	 * @param array $scope Stored scope.
	 * @return bool
	 */
	public function is_expired( array $scope ) {
		return ! empty( $scope['expires'] ) && $scope['expires'] <= time();
	}

	/**
	 * A rule's expiry in the site's timezone, or an empty string for "never".
	 *
	 * @param array  $scope  Stored scope.
	 * @param string $format PHP date format.
	 * @return string
	 */
	public function expiry_text( array $scope, $format = 'Y-m-d H:i' ) {
		return empty( $scope['expires'] ) ? '' : (string) wp_date( $format, $scope['expires'] );
	}

	/**
	 * The scope that applies to a user once their own rule and the rules of
	 * their roles are taken into account.
	 *
	 * @param int $user_id User ID.
	 * @return array|null Null when no rule touches this user.
	 */
	public function for_user( $user_id ) {
		$user_id = (int) $user_id;

		if ( array_key_exists( $user_id, $this->resolved ) ) {
			return $this->resolved[ $user_id ];
		}

		$all = $this->all();

		if ( ! $all ) {
			return null;
		}

		$user = get_userdata( $user_id );

		if ( ! $user ) {
			return null;
		}

		$user_scope  = isset( $all[ 'user:' . $user_id ] ) ? $all[ 'user:' . $user_id ] : null;
		$role_scopes = array();

		foreach ( $user->roles as $role ) {
			if ( isset( $all[ 'role:' . $role ] ) ) {
				$role_scopes[ $role ] = $all[ 'role:' . $role ];
			}
		}

		$scope = $this->resolve( $user_scope, $role_scopes );

		/**
		 * Filters the effective scope of a user.
		 *
		 * @param array|null $scope   Effective scope, or null for "no rule".
		 * @param int        $user_id User ID.
		 */
		$scope = apply_filters( 'rolecoster_user_scope', $scope, $user_id );

		$this->resolved[ $user_id ] = $scope;

		return $scope;
	}

	/**
	 * Decide the effective scope when several rules apply to one user.
	 *
	 * A user can have a rule of their own and can also hold one or more roles
	 * that each have a rule. The policy:
	 *
	 * - Rules add up. The user gets the listed content of every rule that
	 *   applies to them. Each rule keeps its own actions for its own posts, so
	 *   "edit page 5" plus "delete page 9" never becomes "delete page 5".
	 * - Lockdown is sticky. If any applicable rule says "nothing else", the
	 *   user is locked down. Adding a rule can never unlock someone by accident.
	 * - Expiry ends access, not lockdown. An expired rule stops granting its
	 *   posts but still counts for lockdown, so a locked-down user does not
	 *   suddenly gain their role's full rights on the expiry date.
	 *
	 * @param array|null           $user_scope  The user's own scope, if any.
	 * @param array<string, array> $role_scopes Scopes of the user's roles, keyed by role slug.
	 * @return array|null The effective scope, or null for "no rule".
	 */
	private function resolve( $user_scope, array $role_scopes ) {
		$rules = array_values( $role_scopes );

		if ( null !== $user_scope ) {
			$rules[] = $user_scope;
		}

		if ( ! $rules ) {
			return null;
		}

		$effective = array(
			'post_ids' => array(),
			'children' => false,
			'actions'  => array(),
			'lockdown' => false,
			'expires'  => 0,
			'parts'    => array(),
			'expired'  => array(),
		);

		foreach ( $rules as $rule ) {
			$effective['lockdown'] = $effective['lockdown'] || $rule['lockdown'];

			if ( $this->is_expired( $rule ) ) {
				$effective['expired'] = array_merge( $effective['expired'], $rule['post_ids'] );
				continue;
			}

			$effective['parts'][]  = $rule;
			$effective['post_ids'] = array_merge( $effective['post_ids'], $rule['post_ids'] );
			$effective['actions']  = array_merge( $effective['actions'], $rule['actions'] );
			$effective['children'] = $effective['children'] || $rule['children'];
		}

		$effective['post_ids'] = array_values( array_unique( $effective['post_ids'] ) );
		$effective['actions']  = array_values( array_unique( $effective['actions'] ) );
		$effective['expired']  = array_values( array_diff( array_unique( $effective['expired'] ), $effective['post_ids'] ) );

		return $effective;
	}

	/**
	 * The individual rules inside a scope.
	 *
	 * An effective scope carries them in 'parts'; a single stored rule is its
	 * own only part.
	 *
	 * @param array $scope Effective or stored scope.
	 * @return array[]
	 */
	public function parts( array $scope ) {
		return isset( $scope['parts'] ) ? $scope['parts'] : array( $scope );
	}

	/**
	 * Whether a scope lets its subject perform an action on a post.
	 *
	 * @param array   $scope  Effective or stored scope.
	 * @param WP_Post $post   Post being checked.
	 * @param string  $action One of: read, edit, publish, delete.
	 * @return bool
	 */
	public function allows( array $scope, WP_Post $post, $action ) {
		foreach ( $this->parts( $scope ) as $part ) {
			if ( ( 'read' === $action || in_array( $action, $part['actions'], true ) ) && $this->part_covers( $part, $post ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a post is on a scope's list, directly or as a child page.
	 *
	 * @param array   $scope Effective or stored scope.
	 * @param WP_Post $post  Post being checked.
	 * @return bool
	 */
	public function covers( array $scope, WP_Post $post ) {
		foreach ( $this->parts( $scope ) as $part ) {
			if ( $this->part_covers( $part, $post ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether one rule lists a post, directly or as a child page.
	 *
	 * @param array   $part One rule.
	 * @param WP_Post $post Post being checked.
	 * @return bool
	 */
	private function part_covers( array $part, WP_Post $post ) {
		if ( in_array( $post->ID, $part['post_ids'], true ) ) {
			return true;
		}

		if ( $part['children'] && $post->post_parent ) {
			return (bool) array_intersect( get_post_ancestors( $post ), $part['post_ids'] );
		}

		return false;
	}

	/**
	 * Every post ID a scope covers, child pages included.
	 *
	 * @param array $scope Effective or stored scope.
	 * @return int[]
	 */
	public function covered_ids( array $scope ) {
		$ids = array();

		foreach ( $this->parts( $scope ) as $part ) {
			$ids = array_merge( $ids, $this->part_covered_ids( $part ) );
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Every post ID one rule covers, child pages included.
	 *
	 * @param array $scope One rule.
	 * @return int[]
	 */
	private function part_covered_ids( array $scope ) {
		$ids = $scope['post_ids'];

		if ( ! $scope['children'] || ! $ids ) {
			return $ids;
		}

		$parents = $ids;

		// Every type with an admin list. Not "any": that skips types hidden from search.
		$types = array_values( array_diff( get_post_types( array( 'show_ui' => true ) ), array( 'attachment' ) ) );

		// Walk down the page tree one level at a time; ten levels is plenty.
		for ( $depth = 0; $depth < 10 && $parents; $depth++ ) {
			$found = get_posts(
				array(
					'post_type'       => $types,
					'post_status'     => 'any',
					'post_parent__in' => $parents,
					'fields'          => 'ids',
					'posts_per_page'  => 500,
					'no_found_rows'   => true,
				)
			);

			// Only descend into posts not seen yet, so a loop in the tree cannot spin.
			$parents = array_values( array_diff( array_map( 'intval', $found ), $ids ) );
			$ids     = array_merge( $ids, $parents );
		}

		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/**
	 * Forget resolved scopes, e.g. after a rule or a user's roles changed.
	 */
	public function flush() {
		$this->resolved = array();
	}

	/**
	 * Drop a deleted user's scope.
	 *
	 * @param int $user_id Deleted user ID.
	 */
	public function on_user_deleted( $user_id ) {
		$this->delete( 'user:' . (int) $user_id );
	}

	/**
	 * Drop a deleted role's scope.
	 *
	 * @param string $slug Deleted role slug.
	 */
	public function on_role_deleted( $slug ) {
		$this->delete( 'role:' . $slug );
	}

	/**
	 * Remove a deleted post from every scope that lists it.
	 *
	 * @param int $post_id Deleted post ID.
	 */
	public function on_post_deleted( $post_id ) {
		$all     = $this->all();
		$changed = false;

		foreach ( $all as $subject => $scope ) {
			$kept = array_values( array_diff( $scope['post_ids'], array( (int) $post_id ) ) );

			if ( count( $kept ) !== count( $scope['post_ids'] ) ) {
				$all[ $subject ]['post_ids'] = $kept;
				$changed                     = true;
			}
		}

		if ( $changed ) {
			update_option( self::OPTION, $all, true );
			$this->flush();
		}
	}
}
