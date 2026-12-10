<?php
/**
 * Turns stored scopes into actual permission decisions.
 *
 * @package RoleCoster
 */

namespace RoleCoster;

use WP_Error;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Enforcement happens in three layers:
 *
 * 1. map_meta_cap  - the real gate. Answers "may this user edit THIS post?".
 * 2. user_has_cap  - adjusts type-wide capabilities so the admin screens and
 *                    the block editor open for an allowed post, and so a
 *                    locked-down user loses the menus they no longer need.
 * 3. Entry guards  - WordPress has no separate "create" capability for built-in
 *                    post types, so creating new content is blocked where it
 *                    starts: post-new.php, Quick Draft, REST and XML-RPC.
 */
class Enforcer {

	/**
	 * Meta capabilities this plugin decides on, mapped to scope actions.
	 */
	const META_CAPS = array(
		'edit_post'    => 'edit',
		'edit_page'    => 'edit',
		'delete_post'  => 'delete',
		'delete_page'  => 'delete',
		'publish_post' => 'publish',
		'read_post'    => 'read',
		'read_page'    => 'read',
	);

	/**
	 * Post type capability slots that are removed from a locked-down user.
	 */
	const TYPE_CAP_SLOTS = array(
		'edit_posts',
		'edit_others_posts',
		'edit_private_posts',
		'edit_published_posts',
		'publish_posts',
		'delete_posts',
		'delete_others_posts',
		'delete_private_posts',
		'delete_published_posts',
		'read_private_posts',
		'create_posts',
	);

	/**
	 * Capabilities never taken away, even from a locked-down user.
	 *
	 * edit_posts is on this list because WordPress treats it as a general "works
	 * on content" signal: the block editor needs it to load theme styles,
	 * taxonomies, embeds and notes for any post type. Editing other posts is
	 * still refused per post in map_meta_cap(), and creating posts is refused
	 * by the entry guards.
	 */
	const NEVER_STRIP = array( 'read', 'upload_files', 'edit_posts' );

	/**
	 * Scope storage.
	 *
	 * @var Scopes
	 */
	private $scopes;

	/**
	 * Granted and stripped type capabilities per user ID.
	 *
	 * @var array<int, array{grant: array<string, true>, strip: array<string, true>}>
	 */
	private $type_caps = array();

	/**
	 * Constructor.
	 *
	 * @param Scopes $scopes Scope storage.
	 */
	public function __construct( Scopes $scopes ) {
		$this->scopes = $scopes;
	}

	/**
	 * Attach all hooks.
	 */
	public function register() {
		add_filter( 'map_meta_cap', array( $this, 'map_meta_cap' ), 20, 4 );
		add_filter( 'user_has_cap', array( $this, 'user_has_cap' ), 20, 4 );

		add_action( 'update_option_' . Scopes::OPTION, array( $this, 'flush' ) );
		add_action( 'add_option_' . Scopes::OPTION, array( $this, 'flush' ) );
		add_action( 'delete_option_' . Scopes::OPTION, array( $this, 'flush' ) );
		add_action( 'switch_blog', array( $this, 'flush' ) );

		// Entry guards for creating new content.
		add_action( 'load-post-new.php', array( $this, 'guard_new_post_screen' ) );
		add_action( 'admin_action_post-quickdraft-save', array( $this, 'guard_quick_draft' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_guards' ), 99 );
		add_action( 'xmlrpc_call', array( $this, 'guard_xmlrpc' ) );
		add_filter( 'wp_insert_post_data', array( $this, 'guard_status' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( $this, 'guard_author' ), 10, 2 );

		// Keep the admin tidy for restricted users.
		add_action( 'pre_get_posts', array( $this, 'filter_admin_list' ) );
		// Not on admin_menu: WordPress checks page access right after that hook, and
		// a parent menu left with a single submenu loses its identity in that check.
		add_action( 'admin_head', array( $this, 'trim_admin_menu' ) );
		add_action( 'admin_bar_menu', array( $this, 'trim_admin_bar' ), 999 );
		add_action( 'wp_dashboard_setup', array( $this, 'trim_dashboard' ), 999 );
		add_action( 'admin_enqueue_scripts', array( $this, 'hide_add_new_button' ) );
	}

	/**
	 * Forget per-request caches.
	 */
	public function flush() {
		$this->type_caps = array();
		$this->scopes->flush();
	}

	/**
	 * Post types whose content a lockdown covers.
	 *
	 * Posts, pages and every custom type that has an admin screen. Internal
	 * types (attachments, templates, menus, revisions) are left alone.
	 *
	 * @return string[]
	 */
	public function managed_types() {
		$types = array_merge(
			array( 'post', 'page' ),
			array_values(
				get_post_types(
					array(
						'show_ui'  => true,
						'_builtin' => false,
					)
				)
			)
		);

		/**
		 * Filters the post types a lockdown covers.
		 *
		 * @param string[] $types Post type names.
		 */
		return array_values( array_unique( (array) apply_filters( 'rolecoster_managed_post_types', $types ) ) );
	}

	/**
	 * The real gate: decide per post.
	 *
	 * @param string[] $caps    Primitive capabilities WordPress would require.
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id User being checked.
	 * @param array    $args    Extra arguments; the first one is the post ID.
	 * @return string[]
	 */
	public function map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( ! isset( self::META_CAPS[ $cap ] ) || ! $user_id || empty( $args[0] ) ) {
			return $caps;
		}

		$scope = $this->scopes->for_user( $user_id );

		if ( ! $scope ) {
			return $caps;
		}

		$post = $this->subject_post( $args[0] );

		if ( ! $post ) {
			return $caps;
		}

		$action = self::META_CAPS[ $cap ];

		if ( $this->scopes->allows( $scope, $post, $action ) ) {
			return array( 'exist' );
		}

		// Reading published content is never this plugin's business.
		if ( 'read' === $action ) {
			return $caps;
		}

		if ( $scope['lockdown'] ) {
			if ( in_array( $post->post_type, $this->managed_types(), true ) ) {
				return array( 'do_not_allow' );
			}

			// A locked-down user may still manage the media they uploaded.
			if ( 'attachment' === $post->post_type && (int) $post->post_author === (int) $user_id ) {
				return array( 'upload_files' );
			}

			return $caps;
		}

		// Not locked down and not on the list: WordPress decides, but it must not
		// lean on a type-wide capability that only exists because of our grant.
		$user = get_userdata( $user_id );

		foreach ( $caps as $required ) {
			if ( $this->granted_only( $user, $scope, $required ) ) {
				return array( 'do_not_allow' );
			}
		}

		return $caps;
	}

	/**
	 * Whether a user holds a type-wide capability only because a rule granted it.
	 *
	 * Those grants exist so the admin screens and editor open for listed posts.
	 * WordPress also checks the same capabilities directly when publishing or
	 * changing a post's author, so anything that relies on them must first ask
	 * whether the user's own roles would have allowed it.
	 *
	 * @param WP_User|false $user  User.
	 * @param array         $scope Effective scope.
	 * @param string        $cap   Primitive capability.
	 * @return bool
	 */
	private function granted_only( $user, array $scope, $cap ) {
		if ( ! $user instanceof WP_User ) {
			return false;
		}

		$mine = $this->type_caps( $user, $scope );

		// allcaps is built from the user's roles; the user_has_cap grant never lands in it.
		return isset( $mine['grant'][ $cap ] ) && empty( $user->allcaps[ $cap ] );
	}

	/**
	 * Adjust type-wide capabilities for users who have a scope.
	 *
	 * @param array<string, bool> $allcaps Capabilities the user has.
	 * @param string[]            $caps    Required primitive capabilities.
	 * @param array               $args    Check arguments.
	 * @param WP_User             $user    User being checked.
	 * @return array<string, bool>
	 */
	public function user_has_cap( $allcaps, $caps, $args, $user ) {
		if ( ! $user instanceof WP_User || ! $user->ID ) {
			return $allcaps;
		}

		$scope = $this->scopes->for_user( $user->ID );

		if ( ! $scope ) {
			return $allcaps;
		}

		$mine = $this->type_caps( $user, $scope );

		foreach ( $mine['strip'] as $cap => $unused ) {
			unset( $allcaps[ $cap ] );
		}

		foreach ( $mine['grant'] as $cap => $unused ) {
			$allcaps[ $cap ] = true;
		}

		return $allcaps;
	}

	/**
	 * Work out which type-wide capabilities a scope adds and removes.
	 *
	 * Granted: for each post type that has a listed post, the capabilities the
	 * admin screens and editor check before they will even open.
	 * Stripped (lockdown only): every other content capability, so menus for
	 * content the user cannot touch disappear and creation is denied natively.
	 *
	 * @param WP_User $user  User.
	 * @param array   $scope Effective scope.
	 * @return array{grant: array<string, true>, strip: array<string, true>}
	 */
	private function type_caps( WP_User $user, array $scope ) {
		if ( isset( $this->type_caps[ $user->ID ] ) ) {
			return $this->type_caps[ $user->ID ];
		}

		$grant = array();
		$strip = array();

		foreach ( $this->scopes->parts( $scope ) as $part ) {
			foreach ( $part['post_ids'] as $post_id ) {
				$type = get_post_type_object( (string) get_post_type( $post_id ) );

				if ( ! $type ) {
					continue;
				}

				$grant[ $type->cap->edit_posts ]        = true;
				$grant[ $type->cap->edit_others_posts ] = true;

				if ( in_array( 'publish', $part['actions'], true ) ) {
					$grant[ $type->cap->publish_posts ] = true;
				}
			}
		}

		if ( $scope['lockdown'] ) {
			foreach ( $this->managed_types() as $name ) {
				$type = get_post_type_object( $name );

				if ( ! $type ) {
					continue;
				}

				foreach ( self::TYPE_CAP_SLOTS as $slot ) {
					if ( isset( $type->cap->$slot ) ) {
						$strip[ $type->cap->$slot ] = true;
					}
				}
			}

			$strip = array_diff_key( $strip, $grant, array_flip( self::NEVER_STRIP ) );
		}

		$result = array(
			'grant' => $grant,
			'strip' => $strip,
		);

		// Post types register during init; only trust the answer once all are in.
		if ( did_action( 'wp_loaded' ) ) {
			$this->type_caps[ $user->ID ] = $result;
		}

		return $result;
	}

	/**
	 * Whether a user may create new content of a post type.
	 *
	 * @param WP_User $user User.
	 * @param string  $type Post type name.
	 * @return bool
	 */
	public function can_create( WP_User $user, $type ) {
		$scope = $this->scopes->for_user( $user->ID );

		if ( ! $scope ) {
			return true;
		}

		$object = get_post_type_object( $type );

		if ( ! $object ) {
			return true;
		}

		if ( $scope['lockdown'] ) {
			return ! in_array( $type, $this->managed_types(), true );
		}

		// Without lockdown, creating is fine only if the role allows it by itself.
		return ! empty( $user->allcaps[ $object->cap->create_posts ] );
	}

	/**
	 * Whether a user's view of a post type is limited to their listed posts.
	 *
	 * @param WP_User $user  User.
	 * @param array   $scope Effective scope.
	 * @param string  $type  Post type name.
	 * @return bool
	 */
	private function limits_type( WP_User $user, array $scope, $type ) {
		if ( $scope['lockdown'] ) {
			return in_array( $type, $this->managed_types(), true );
		}

		$object = get_post_type_object( $type );

		return $object && empty( $user->allcaps[ $object->cap->edit_posts ] );
	}

	/**
	 * Resolve the post a capability check is really about.
	 *
	 * Revisions and autosaves inherit the rules of the post they belong to.
	 *
	 * @param int|WP_Post $post Post or post ID.
	 * @return WP_Post|null
	 */
	private function subject_post( $post ) {
		$post = get_post( $post );

		if ( $post && 'revision' === $post->post_type && $post->post_parent ) {
			$post = get_post( $post->post_parent );
		}

		return $post instanceof WP_Post ? $post : null;
	}

	/**
	 * Explain, in words, how a decision for one user and post comes about.
	 *
	 * @param int    $user_id User ID.
	 * @param int    $post_id Post ID.
	 * @param string $action  One of: edit, publish, delete.
	 * @return array{allowed: bool, reason: string}
	 */
	public function explain( $user_id, $post_id, $action ) {
		$meta_cap = array_search( $action, self::META_CAPS, true );
		$allowed  = user_can( $user_id, $meta_cap, $post_id );
		$scope    = $this->scopes->for_user( $user_id );
		$post     = $this->subject_post( $post_id );

		if ( ! $scope ) {
			$reason = __( 'No Role-Coster rule applies to this user, so their role capabilities decide.', 'role-coster' );
		} elseif ( $post && $this->scopes->allows( $scope, $post, $action ) ) {
			$reason = __( 'This post is on the user\'s list and the action is permitted by their rule.', 'role-coster' );
		} elseif ( $post && $this->scopes->covers( $scope, $post ) ) {
			$reason = $scope['lockdown']
				? __( 'This post is on the user\'s list, but the rule does not include this action and the user is locked down.', 'role-coster' )
				: __( 'This post is on the user\'s list, but the rule does not include this action, so their role capabilities decide.', 'role-coster' );
		} elseif ( $post && ! empty( $scope['expired'] ) && in_array( $post->ID, $scope['expired'], true ) ) {
			$reason = $scope['lockdown']
				? __( 'This post was on the user\'s list, but that access has expired. The user is still locked down.', 'role-coster' )
				: __( 'This post was on the user\'s list, but that access has expired, so their role capabilities decide.', 'role-coster' );
		} elseif ( $scope['lockdown'] ) {
			$reason = __( 'The user is locked down and this post is not on their list.', 'role-coster' );
		} else {
			$reason = __( 'This post is not on the user\'s list, so their role capabilities decide.', 'role-coster' );
		}

		return array(
			'allowed' => $allowed,
			'reason'  => $reason,
		);
	}

	/**
	 * Block the "Add New" screen.
	 */
	public function guard_new_post_screen() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing parameter.
		$type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : 'post';

		if ( ! $this->can_create( wp_get_current_user(), $type ) ) {
			wp_die(
				esc_html__( 'Your account is limited to specific content and cannot create new items here.', 'role-coster' ),
				esc_html__( 'Not allowed', 'role-coster' ),
				array(
					'response'  => 403,
					'back_link' => true,
				)
			);
		}
	}

	/**
	 * Block the dashboard's Quick Draft form.
	 */
	public function guard_quick_draft() {
		if ( ! $this->can_create( wp_get_current_user(), 'post' ) ) {
			wp_die(
				esc_html__( 'Your account is limited to specific content and cannot create new items here.', 'role-coster' ),
				esc_html__( 'Not allowed', 'role-coster' ),
				array( 'response' => 403 )
			);
		}
	}

	/**
	 * Add a creation guard to every post type exposed over REST.
	 */
	public function register_rest_guards() {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			add_filter( "rest_pre_insert_{$type}", array( $this, 'guard_rest_insert' ), 10, 2 );
		}
	}

	/**
	 * Block creating a post over REST. Updates pass through untouched.
	 *
	 * @param \stdClass|WP_Error $prepared Post data about to be saved.
	 * @param \WP_REST_Request   $request  Request.
	 * @return \stdClass|WP_Error
	 */
	public function guard_rest_insert( $prepared, $request ) {
		if ( is_wp_error( $prepared ) || ! empty( $prepared->ID ) ) {
			return $prepared;
		}

		$type = isset( $prepared->post_type ) ? $prepared->post_type : 'post';

		if ( ! $this->can_create( wp_get_current_user(), $type ) ) {
			return new WP_Error(
				'rolecoster_cannot_create',
				__( 'Your account is limited to specific content and cannot create new items here.', 'role-coster' ),
				array( 'status' => 403 )
			);
		}

		return $prepared;
	}

	/**
	 * Block creating posts over XML-RPC for users with any creation limit.
	 *
	 * @param string $method XML-RPC method name.
	 */
	public function guard_xmlrpc( $method ) {
		if ( ! in_array( $method, array( 'wp.newPost', 'wp.newPage', 'metaWeblog.newPost', 'blogger.newPost' ), true ) ) {
			return;
		}

		$user = wp_get_current_user();

		foreach ( $this->managed_types() as $type ) {
			if ( ! $this->can_create( $user, $type ) && current_user_can( get_post_type_object( $type )->cap->create_posts ) ) {
				wp_die( esc_html__( 'Your account is limited to specific content and cannot create new items here.', 'role-coster' ), '', array( 'response' => 403 ) );
			}
		}
	}

	/**
	 * Only let a post enter or leave a published state when the user may
	 * publish it.
	 *
	 * WordPress decides this with the type-wide publish capability, which a
	 * rule with "publish" grants so the editor offers the button. Here the
	 * decision is narrowed back to what the rule and the user's roles allow.
	 * Leaving a published state is covered as well.
	 *
	 * @param array $data    Post data about to be written.
	 * @param array $postarr Raw post data, including the ID on updates.
	 * @return array
	 */
	public function guard_status( $data, $postarr ) {
		$user_id = get_current_user_id();
		$scope   = $user_id ? $this->scopes->for_user( $user_id ) : null;

		if ( ! $scope || empty( $data['post_type'] ) || empty( $data['post_status'] ) ) {
			return $data;
		}

		$post_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		$post    = $post_id ? get_post( $post_id ) : null;
		$before  = $post ? $post->post_status : 'new';

		if ( $data['post_status'] === $before ) {
			return $data;
		}

		$statuses = array( $data['post_status'], $before );

		// Trashing is the "delete" action's business; draft <-> pending is harmless.
		if ( in_array( 'trash', $statuses, true ) || ! array_intersect( $statuses, array( 'publish', 'future', 'private' ) ) ) {
			return $data;
		}

		if ( ! $this->may_publish( get_userdata( $user_id ), $scope, $post, $data['post_type'] ) ) {
			// A new post goes to review, as WordPress does for contributors.
			$data['post_status'] = $post ? $post->post_status : 'pending';
		}

		return $data;
	}

	/**
	 * Whether a user may change the published state of a post.
	 *
	 * @param WP_User|false $user  User.
	 * @param array         $scope Effective scope.
	 * @param WP_Post|null  $post  Existing post, or null for a new one.
	 * @param string        $type  Post type name.
	 * @return bool
	 */
	private function may_publish( $user, array $scope, $post, $type ) {
		if ( $post && $this->scopes->allows( $scope, $post, 'publish' ) ) {
			return true;
		}

		$object = get_post_type_object( $type );

		if ( ! $object || ! $user instanceof WP_User ) {
			return true;
		}

		// Locked down: only a listed post whose rule includes "publish".
		if ( $scope['lockdown'] && in_array( $type, $this->managed_types(), true ) ) {
			return false;
		}

		// Otherwise the user's roles decide, without the help of our grant.
		return ! $this->granted_only( $user, $scope, $object->cap->publish_posts );
	}

	/**
	 * Keep a post's author unchanged when the user could only change it
	 * because a rule granted "edit others' posts" for the post type.
	 *
	 * A rule lets someone work on a post; who wrote it stays as it was.
	 *
	 * @param array $data    Post data about to be written.
	 * @param array $postarr Raw post data, including the ID on updates.
	 * @return array
	 */
	public function guard_author( $data, $postarr ) {
		$user_id = get_current_user_id();
		$scope   = $user_id ? $this->scopes->for_user( $user_id ) : null;
		$object  = $scope && ! empty( $data['post_type'] ) ? get_post_type_object( $data['post_type'] ) : null;

		if ( ! $object || ! isset( $data['post_author'] ) ) {
			return $data;
		}

		$post_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		$post    = $post_id ? get_post( $post_id ) : null;
		$keep    = $post ? (int) $post->post_author : $user_id;

		if ( (int) $data['post_author'] !== $keep && $this->granted_only( get_userdata( $user_id ), $scope, $object->cap->edit_others_posts ) ) {
			$data['post_author'] = $keep;
		}

		return $data;
	}

	/**
	 * Show a restricted user only their own posts in the admin list tables.
	 *
	 * This is a convenience, not the security boundary: map_meta_cap already
	 * refuses edits. It simply stops the list filling with rows they cannot open.
	 *
	 * @param \WP_Query $query Query being prepared.
	 */
	public function filter_admin_list( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || ! function_exists( 'get_current_screen' ) ) {
			return;
		}

		$screen = get_current_screen();

		if ( ! $screen || 'edit' !== $screen->base ) {
			return;
		}

		$user  = wp_get_current_user();
		$scope = $this->scopes->for_user( $user->ID );
		$type  = $query->get( 'post_type' );
		$type  = $type ? $type : 'post';

		if ( ! $scope || ! is_string( $type ) || ! $this->limits_type( $user, $scope, $type ) ) {
			return;
		}

		$ids = $this->scopes->covered_ids( $scope );

		$query->set( 'post__in', $ids ? $ids : array( 0 ) );
	}

	/**
	 * Remove menu entries a restricted user has no use for: "Add New" where they
	 * cannot create, and whole content menus where nothing is on their list.
	 */
	public function trim_admin_menu() {
		$user  = wp_get_current_user();
		$scope = $this->scopes->for_user( $user->ID );

		if ( ! $scope ) {
			return;
		}

		$listed = array();

		foreach ( $scope['post_ids'] as $post_id ) {
			$listed[ (string) get_post_type( $post_id ) ] = true;
		}

		foreach ( get_post_types( array( 'show_ui' => true ) ) as $type ) {
			$parent = 'post' === $type ? 'edit.php' : "edit.php?post_type={$type}";

			if ( $this->limits_type( $user, $scope, $type ) && ! isset( $listed[ $type ] ) ) {
				remove_menu_page( $parent );
				continue;
			}

			if ( ! $this->can_create( $user, $type ) ) {
				remove_submenu_page( $parent, 'post' === $type ? 'post-new.php' : "post-new.php?post_type={$type}" );
			}
		}
	}

	/**
	 * Remove "+ New" toolbar entries the user cannot use.
	 *
	 * @param \WP_Admin_Bar $bar Toolbar.
	 */
	public function trim_admin_bar( $bar ) {
		$user  = wp_get_current_user();
		$scope = $this->scopes->for_user( $user->ID );

		if ( ! $scope ) {
			return;
		}

		foreach ( get_post_types( array( 'show_in_admin_bar' => true ) ) as $type ) {
			if ( ! $this->can_create( $user, $type ) ) {
				$bar->remove_node( "new-{$type}" );
			}
		}

		// The "+ New" parent links to "new post"; drop it when that is off limits.
		if ( ! $this->can_create( $user, 'post' ) ) {
			$bar->remove_node( 'new-content' );
		}
	}

	/**
	 * Remove the Quick Draft dashboard widget when the user cannot create posts.
	 */
	public function trim_dashboard() {
		if ( ! $this->can_create( wp_get_current_user(), 'post' ) ) {
			remove_meta_box( 'dashboard_quick_press', 'dashboard', 'side' );
		}
	}

	/**
	 * Hide the "Add New" button above list tables when it would only lead to an error.
	 *
	 * @param string $hook Current admin page.
	 */
	public function hide_add_new_button( $hook ) {
		if ( 'edit.php' !== $hook && 'post.php' !== $hook ) {
			return;
		}

		$screen = get_current_screen();

		if ( $screen && $screen->post_type && ! $this->can_create( wp_get_current_user(), $screen->post_type ) ) {
			wp_add_inline_style( 'common', '.wrap .page-title-action{display:none}' );
		}
	}
}
