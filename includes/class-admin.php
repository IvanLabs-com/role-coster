<?php
/**
 * Dashboard screen under Users > Role-Coster.
 *
 * @package RoleCoster
 */

namespace RoleCoster;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the admin page and handles its forms.
 *
 * Every form posts to admin-post.php, is checked for capability and nonce,
 * calls the same services WP-CLI uses, then redirects back with a notice.
 */
class Admin {

	const PAGE = 'rolecoster';

	/**
	 * Role service.
	 *
	 * @var Roles
	 */
	private $roles;

	/**
	 * Scope service.
	 *
	 * @var Scopes
	 */
	private $scopes;

	/**
	 * Capability reference.
	 *
	 * @var Capabilities
	 */
	private $capabilities;

	/**
	 * Enforcer, used to explain decisions.
	 *
	 * @var Enforcer
	 */
	private $enforcer;

	/**
	 * Export and import.
	 *
	 * @var Portability
	 */
	private $portability;

	/**
	 * Constructor.
	 *
	 * @param Roles        $roles        Role service.
	 * @param Scopes       $scopes       Scope service.
	 * @param Capabilities $capabilities Capability reference.
	 * @param Enforcer     $enforcer     Enforcer.
	 * @param Portability  $portability  Export and import.
	 */
	public function __construct( Roles $roles, Scopes $scopes, Capabilities $capabilities, Enforcer $enforcer, Portability $portability ) {
		$this->roles        = $roles;
		$this->scopes       = $scopes;
		$this->capabilities = $capabilities;
		$this->enforcer     = $enforcer;
		$this->portability  = $portability;
	}

	/**
	 * Attach hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );
		add_filter( 'admin_footer_text', array( $this, 'footer_text' ) );

		foreach ( array( 'create_role', 'rename_role', 'save_role', 'reset_role', 'delete_role', 'save_rule', 'delete_rule', 'export', 'import' ) as $action ) {
			add_action( 'admin_post_rolecoster_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * Capability needed to use the screen.
	 *
	 * @return string
	 */
	public static function capability() {
		/**
		 * Filters the capability required to manage roles and rules.
		 *
		 * @param string $capability Capability name.
		 */
		return (string) apply_filters( 'rolecoster_manage_capability', 'manage_options' );
	}

	/**
	 * REST route the post picker searches with.
	 *
	 * WordPress's own /wp/v2/search only finds published content, while a rule
	 * may well be prepared for a draft or a private page.
	 */
	public static function register_rest() {
		register_rest_route(
			'rolecoster/v1',
			'/posts',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_search_posts' ),
				'permission_callback' => static function () {
					return current_user_can( self::capability() );
				},
				'args'                => array(
					'search' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Find posts of every status except trash, by title, content or ID.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<int, array{id: int, title: string, subtype: string, status: string}>
	 */
	public static function rest_search_posts( $request ) {
		$term  = trim( (string) $request['search'] );
		$types = services()['enforcer']->managed_types();
		$found = get_posts(
			array(
				'post_type'      => $types,
				'post_status'    => 'any',
				's'              => $term,
				'posts_per_page' => 10,
				'no_found_rows'  => true,
			)
		);

		// A typed ID goes to the top of the list.
		$by_id = ctype_digit( $term ) ? get_post( (int) $term ) : null;

		if ( $by_id && in_array( $by_id->post_type, $types, true ) && 'trash' !== $by_id->post_status ) {
			array_unshift( $found, $by_id );
		}

		$out = array();

		foreach ( $found as $post ) {
			$status = get_post_status_object( $post->post_status );

			$out[ $post->ID ] = array(
				'id'      => $post->ID,
				// Shown with textContent, so entities must already be decoded.
				'title'   => html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, get_bloginfo( 'charset' ) ),
				'subtype' => $post->post_type,
				'status'  => 'publish' === $post->post_status || ! $status ? '' : $status->label,
			);
		}

		return array_values( $out );
	}

	/**
	 * Register the menu entry.
	 */
	public function add_page() {
		add_users_page(
			__( 'Role-Coster', 'role-coster' ),
			__( 'Role-Coster', 'role-coster' ),
			self::capability(),
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Add a "Manage" link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( $this->url() ) . '">' . esc_html__( 'Manage', 'role-coster' ) . '</a>' );

		return $links;
	}

	/**
	 * Load assets on our screen only.
	 *
	 * @param string $hook Current admin page.
	 */
	public function enqueue( $hook ) {
		if ( 'users_page_' . self::PAGE !== $hook ) {
			return;
		}

		$base = plugin_dir_url( PLUGIN_FILE ) . 'assets/';
		$dir  = plugin_dir_path( PLUGIN_FILE ) . 'assets/';

		// While debugging, version assets by file time so edits are never served stale.
		$debug = defined( 'WP_DEBUG' ) && WP_DEBUG;

		wp_enqueue_style( 'rolecoster-admin', $base . 'admin.css', array(), $debug ? (string) filemtime( $dir . 'admin.css' ) : VERSION );
		wp_enqueue_script( 'rolecoster-admin', $base . 'admin.js', array( 'wp-api-fetch' ), $debug ? (string) filemtime( $dir . 'admin.js' ) : VERSION, true );
		wp_localize_script(
			'rolecoster-admin',
			'roleCoster',
			array(
				'remove'    => __( 'Remove', 'role-coster' ),
				'noResults' => __( 'Nothing found.', 'role-coster' ),
				'confirm'   => __( 'Are you sure? This cannot be undone.', 'role-coster' ),
			)
		);

		$slug = sanitize_key( $this->query( 'role' ) );
		$tab  = $this->query( 'tab' );

		if ( 'caps' === $tab ) {
			$slug = '';
		}

		if ( 'caps' === $tab || ( 'rules' !== $tab && $this->roles->exists( $slug ) ) ) {
			wp_enqueue_script( 'rolecoster-guide', $base . 'cap-guide.js', array(), $debug ? (string) filemtime( $dir . 'cap-guide.js' ) : VERSION, true );
			wp_add_inline_script( 'rolecoster-guide', 'window.roleCosterGuide = ' . wp_json_encode( $this->guide_data( $slug ) ) . ';', 'before' );
		}
	}

	/**
	 * Every capability worth showing: those any role holds, plus documented
	 * ones nobody holds yet.
	 *
	 * @return string[]
	 */
	private function all_caps() {
		$caps = array_unique( array_merge( $this->roles->known_caps(), $this->capabilities->documented() ) );
		sort( $caps );

		return $caps;
	}

	/**
	 * Everything the capability guide sidebar needs.
	 *
	 * @param string $slug Role being edited, or an empty string on the Capabilities tab.
	 * @return array
	 */
	private function guide_data( $slug ) {
		$roles   = $this->roles->all();
		$holders = array();
		$urls    = array();

		foreach ( $roles as $role ) {
			$urls[ $role['name'] ] = $this->url( array( 'role' => $role['slug'] ) );

			foreach ( $role['caps'] as $cap ) {
				$holders[ $cap ][] = $role['name'];
			}
		}

		$caps = $this->capabilities->describe_all( $this->all_caps() );

		foreach ( $caps as $cap => $entry ) {
			$caps[ $cap ]['roles'] = isset( $holders[ $cap ] ) ? $holders[ $cap ] : array();
		}

		return array(
			'role'     => '' !== $slug ? $roles[ $slug ]['name'] : '',
			'roleUrls' => '' !== $slug ? array() : $urls,
			'caps'     => $caps,
			'groups' => $this->capabilities->groups(),
			'risks'  => $this->capabilities->risks(),
			'text'   => array(
				/* translators: %s: role name. */
				'has'        => __( '%s has this capability', 'role-coster' ),
				/* translators: %s: role name. */
				'hasNot'     => __( '%s does not have this capability', 'role-coster' ),
				'unsaved'    => __( 'not saved yet', 'role-coster' ),
				'what'       => __( 'What it does', 'role-coster' ),
				'can'        => __( 'With this, someone can', 'role-coster' ),
				'caution'    => __( 'Keep in mind', 'role-coster' ),
				'roles'      => __( 'Roles that have it now', 'role-coster' ),
				'noRoles'    => __( 'No role has it at the moment.', 'role-coster' ),
				'related'    => __( 'Related capabilities', 'role-coster' ),
				'back'       => __( 'How capabilities work', 'role-coster' ),
				'introTitle' => __( 'How capabilities work', 'role-coster' ),
				'introUser'  => __( 'User', 'role-coster' ),
				'introRole'  => __( 'Role', 'role-coster' ),
				'introCaps'  => __( 'Capabilities', 'role-coster' ),
				'intro1'     => __( 'A capability is one specific permission, such as "publish posts" or "install plugins". WordPress asks about a capability every time someone tries to do something.', 'role-coster' ),
				'intro2'     => __( 'A role is a named bundle of capabilities. Every user holds a role, and can do exactly what the capabilities in it allow. Change the bundle here and everyone with this role changes with it.', 'role-coster' ),
				'intro3'     => '' !== $slug
					? __( 'Tick a box to give this role a capability, untick it to take it away. Nothing changes until you save.', 'role-coster' )
					: __( 'This is the full list for this site. Pick any capability to see what it unlocks and which roles have it. To change who has it, open a role from the Roles tab.', 'role-coster' ),
				/* translators: 1: number of capabilities shown, 2: total number of capabilities. */
				'count'      => __( 'Showing %1$s of %2$s', 'role-coster' ),
				'legend'     => __( 'How risky is a capability?', 'role-coster' ),
				'hint'       => '' !== $slug
					? __( 'Select the info icon next to any capability for a full explanation.', 'role-coster' )
					: __( 'Select any capability in the list for a full explanation.', 'role-coster' ),
			),
		);
	}

	/**
	 * URL of the screen, with optional query arguments.
	 *
	 * @param array<string, string> $args Query arguments.
	 * @return string
	 */
	private function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'users.php' ) );
	}

	/**
	 * Read a string from the query string.
	 *
	 * @param string $key Query argument name.
	 * @return string
	 */
	private function query( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing parameter.
		return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * Render the screen.
	 */
	public function render() {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}

		$tab = in_array( $this->query( 'tab' ), array( 'rules', 'caps', 'tools' ), true ) ? $this->query( 'tab' ) : 'roles';

		echo '<div class="wrap rolecoster">';
		echo '<h1>' . esc_html__( 'Role-Coster', 'role-coster' ) . '</h1>';

		$this->render_notice();

		echo '<nav class="nav-tab-wrapper">';
		printf(
			'<a href="%s" class="nav-tab %s">%s</a>',
			esc_url( $this->url() ),
			'roles' === $tab ? 'nav-tab-active' : '',
			esc_html__( 'Roles', 'role-coster' )
		);
		printf(
			'<a href="%s" class="nav-tab %s">%s</a>',
			esc_url( $this->url( array( 'tab' => 'rules' ) ) ),
			'rules' === $tab ? 'nav-tab-active' : '',
			esc_html__( 'Access rules', 'role-coster' )
		);
		printf(
			'<a href="%s" class="nav-tab %s">%s</a>',
			esc_url( $this->url( array( 'tab' => 'caps' ) ) ),
			'caps' === $tab ? 'nav-tab-active' : '',
			esc_html__( 'Capabilities', 'role-coster' )
		);
		printf(
			'<a href="%s" class="nav-tab %s">%s</a>',
			esc_url( $this->url( array( 'tab' => 'tools' ) ) ),
			'tools' === $tab ? 'nav-tab-active' : '',
			esc_html__( 'Tools', 'role-coster' )
		);
		echo '</nav>';

		if ( 'tools' === $tab ) {
			$this->render_tools();
		} elseif ( 'caps' === $tab ) {
			$this->render_caps();
		} elseif ( 'rules' === $tab ) {
			$subject = $this->query( 'subject' );

			if ( '' !== $subject || 'new' === $this->query( 'view' ) ) {
				$this->render_rule_form( $subject );
			} else {
				$this->render_rules();
				$this->render_tester();
			}
		} elseif ( '' !== $this->query( 'role' ) && $this->roles->exists( $this->query( 'role' ) ) ) {
			$this->render_role_form( $this->query( 'role' ) );
		} else {
			$this->render_roles();
		}

		echo '</div>';
	}

	/**
	 * Show and clear the notice left by the last form submission.
	 */
	private function render_notice() {
		$key    = 'rolecoster_notice_' . get_current_user_id();
		$notice = get_transient( $key );

		if ( ! is_array( $notice ) ) {
			return;
		}

		delete_transient( $key );

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			'error' === $notice['type'] ? 'error' : 'success',
			esc_html( $notice['message'] )
		);
	}

	/**
	 * Roles overview and the "add role" form.
	 */
	private function render_roles() {
		$roles = $this->roles->all();

		echo '<p class="description">' . esc_html__( 'Roles decide what a group of users can do across the whole site. To limit someone to particular pages, add an access rule.', 'role-coster' ) . '</p>';

		$this->render_risk_notice( $roles );

		echo '<table class="wp-list-table widefat striped rolecoster-table"><thead><tr>';
		foreach ( array( __( 'Role', 'role-coster' ), __( 'Slug', 'role-coster' ), __( 'Users', 'role-coster' ), __( 'Capabilities', 'role-coster' ), __( 'Risk', 'role-coster' ), __( 'Access rule', 'role-coster' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $roles as $role ) {
			$subject = 'role:' . $role['slug'];
			$scope   = $this->scopes->get( $subject );

			echo '<tr>';
			$edit = $this->url( array( 'role' => $role['slug'] ) );

			printf(
				'<td><strong><a href="%s">%s</a></strong>%s',
				esc_url( $edit ),
				esc_html( $role['name'] ),
				$role['builtin'] ? '' : ' <span class="rolecoster-tag">' . esc_html__( 'Custom', 'role-coster' ) . '</span>'
			);
			printf(
				'<div class="rolecoster-actions"><a href="%s">%s</a> | <a href="%s">%s</a> | <a href="%s">%s</a>',
				esc_url( $edit ),
				esc_html__( 'Capabilities', 'role-coster' ),
				esc_url( $edit . '#rolecoster-rename' ),
				esc_html__( 'Rename', 'role-coster' ),
				esc_url( $this->url( array( 'clone' => $role['slug'] ) ) . '#rolecoster-add' ),
				esc_html__( 'Duplicate', 'role-coster' )
			);
			if ( 'administrator' !== $role['slug'] ) {
				printf( ' | <a href="%s" class="submitdelete">%s</a>', esc_url( $edit . '#rolecoster-delete' ), esc_html__( 'Delete', 'role-coster' ) );
			}
			echo '</div></td>';
			echo '<td><code>' . esc_html( $role['slug'] ) . '</code></td>';
			printf(
				'<td><a href="%s">%s</a></td>',
				esc_url( add_query_arg( 'role', $role['slug'], admin_url( 'users.php' ) ) ),
				esc_html( number_format_i18n( $role['users'] ) )
			);
			echo '<td>' . esc_html( number_format_i18n( count( $role['caps'] ) ) ) . '</td>';
			echo '<td>' . $this->risk_badges( $role['caps'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in risk_badges().
			printf(
				'<td><a href="%s">%s</a></td>',
				esc_url(
					$this->url(
						array(
							'tab'     => 'rules',
							'subject' => $subject,
						)
					)
				),
				$scope ? esc_html( $this->summary( $scope ) ) : esc_html__( 'Add rule', 'role-coster' )
			);
			echo '</tr>';
		}

		echo '</tbody></table>';

		$clone = sanitize_key( $this->query( 'clone' ) );

		echo '<h2 id="rolecoster-add">' . esc_html__( 'Add a custom role', 'role-coster' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Create your own role from scratch, or start from a copy of an existing one and adjust it. New roles appear in every role dropdown in WordPress, so you can assign them to users straight away.', 'role-coster' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="rolecoster_create_role">';
		$this->nonce_field( 'rolecoster_create_role' );

		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="rolecoster-role-name">' . esc_html__( 'Name', 'role-coster' ) . '</label></th>';
		echo '<td><input type="text" class="regular-text" id="rolecoster-role-name" name="role_name" placeholder="' . esc_attr__( 'Page Keeper', 'role-coster' ) . '" required></td></tr>';
		echo '<tr><th scope="row"><label for="rolecoster-role-slug">' . esc_html__( 'Slug', 'role-coster' ) . '</label></th>';
		echo '<td><input type="text" class="regular-text code" id="rolecoster-role-slug" name="role_slug" pattern="[a-z0-9_\-]*" placeholder="page_keeper">';
		echo '<p class="description">' . esc_html__( 'Optional. The permanent internal name, in lowercase letters, numbers and underscores. Left empty, it is made from the name. It cannot be changed later.', 'role-coster' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="rolecoster-role-clone">' . esc_html__( 'Start from', 'role-coster' ) . '</label></th><td>';
		echo '<select id="rolecoster-role-clone" name="clone">';
		echo '<option value="">' . esc_html__( 'Blank (can only read)', 'role-coster' ) . '</option>';
		foreach ( $roles as $role ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $role['slug'] ),
				selected( $role['slug'], $clone, false ),
				/* translators: %s: role name. */
				esc_html( sprintf( __( 'Copy of %s', 'role-coster' ), $role['name'] ) )
			);
		}
		echo '</select></td></tr>';
		echo '</tbody></table>';

		submit_button( __( 'Add role', 'role-coster' ) );
		echo '</form>';
	}

	/**
	 * Capability editor for one role.
	 *
	 * @param string $slug Role slug.
	 */
	private function render_role_form( $slug ) {
		$roles = $this->roles->all();
		$role  = $roles[ $slug ];

		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( $this->url() ), esc_html__( 'All roles', 'role-coster' ) );

		echo '<div class="rolecoster-layout"><div class="rolecoster-main">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rolecoster-rename" id="rolecoster-rename">';
		echo '<input type="hidden" name="action" value="rolecoster_rename_role">';
		echo '<input type="hidden" name="role" value="' . esc_attr( $slug ) . '">';
		$this->nonce_field( 'rolecoster_rename_role_' . $slug );
		echo '<label for="rolecoster-rename-name">' . esc_html__( 'Role name', 'role-coster' ) . '</label> ';
		echo '<input type="text" id="rolecoster-rename-name" name="role_name" class="regular-text" value="' . esc_attr( $role['name'] ) . '" required> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Rename', 'role-coster' ) . '</button>';
		echo ' <span class="rolecoster-rename__slug">' . esc_html__( 'Slug:', 'role-coster' ) . ' <code>' . esc_html( $slug ) . '</code></span>';
		if ( ! $role['builtin'] ) {
			echo ' <span class="rolecoster-tag">' . esc_html__( 'Custom', 'role-coster' ) . '</span>';
		}
		echo '</form>';

		/* translators: %s: role name. */
		echo '<h2>' . esc_html( sprintf( __( 'Capabilities of %s', 'role-coster' ), $role['name'] ) ) . '</h2>';

		$this->render_toolbar();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="rolecoster_save_role">';
		echo '<input type="hidden" name="role" value="' . esc_attr( $slug ) . '">';
		$this->nonce_field( 'rolecoster_save_role_' . $slug );

		$labels = $this->capabilities->groups();

		foreach ( $this->group_caps( $this->all_caps() ) as $group => $caps ) {
			printf(
				'<fieldset class="rolecoster-group"><legend data-group="%s">%s</legend><div class="rolecoster-caps">',
				esc_attr( $group ),
				esc_html( $labels[ $group ] )
			);

			foreach ( $caps as $cap ) {
				$locked = 'administrator' === $slug && in_array( $cap, Roles::PROTECTED_ADMIN_CAPS, true );
				$entry  = $this->capabilities->describe( $cap );

				printf(
					'<div class="rolecoster-cap" data-cap="%1$s" data-risk="%4$s"><label><input type="checkbox" name="caps[]" value="%1$s" %2$s %3$s> <code>%1$s</code></label>',
					esc_attr( $cap ),
					checked( in_array( $cap, $role['caps'], true ), true, false ),
					$locked ? 'aria-disabled="true" class="rolecoster-locked"' : '',
					esc_attr( $entry['risk'] )
				);
				printf(
					'<button type="button" class="rolecoster-info rolecoster-info--%1$s" data-cap="%2$s" aria-controls="rolecoster-help" aria-pressed="false" aria-label="%3$s"></button></div>',
					esc_attr( $entry['risk'] ),
					esc_attr( $cap ),
					/* translators: 1: capability name, 2: what the capability is, e.g. "Publish posts". */
					esc_attr( sprintf( __( 'Explain %1$s: %2$s', 'role-coster' ), $cap, $entry['title'] ) )
				);
			}

			echo '</div></fieldset>';
		}

		echo '<table class="form-table" role="presentation"><tbody><tr>';
		echo '<th scope="row"><label for="rolecoster-new-caps">' . esc_html__( 'Custom capabilities', 'role-coster' ) . '</label></th>';
		echo '<td><input type="text" class="regular-text" id="rolecoster-new-caps" name="new_caps" placeholder="manage_newsletter, view_reports">';
		echo '<p class="description">' . esc_html__( 'Comma-separated. New names are created and given to this role; your theme or other plugins can then check for them.', 'role-coster' ) . '</p></td>';
		echo '</tr></tbody></table>';

		submit_button( __( 'Save capabilities', 'role-coster' ) );
		echo '</form>';

		if ( $role['builtin'] ) {
			echo '<hr><h2 id="rolecoster-reset">' . esc_html__( 'Reset to WordPress defaults', 'role-coster' ) . '</h2>';
			echo '<p class="description">' . esc_html__( 'Puts this role back exactly as WordPress ships it: its original name and capabilities. Other roles are not touched.', 'role-coster' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rolecoster-confirm">';
			echo '<input type="hidden" name="action" value="rolecoster_reset_role">';
			echo '<input type="hidden" name="role" value="' . esc_attr( $slug ) . '">';
			$this->nonce_field( 'rolecoster_reset_role_' . $slug );
			submit_button( __( 'Reset this role', 'role-coster' ), 'secondary', 'rolecoster_reset' );
			echo '</form>';
		}

		if ( 'administrator' !== $slug ) {
			$this->render_delete_role( $slug, $role, $roles );
		}

		echo '</div>';

		$this->render_help_panel();

		echo '</div>';
	}

	/**
	 * "Delete this role" form.
	 *
	 * @param string $slug  Role slug.
	 * @param array  $role  Role being edited.
	 * @param array  $roles All roles.
	 */
	private function render_delete_role( $slug, array $role, array $roles ) {

		echo '<hr><h2 id="rolecoster-delete">' . esc_html__( 'Delete this role', 'role-coster' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rolecoster-confirm">';
		echo '<input type="hidden" name="action" value="rolecoster_delete_role">';
		echo '<input type="hidden" name="role" value="' . esc_attr( $slug ) . '">';
		$this->nonce_field( 'rolecoster_delete_role_' . $slug );
		echo '<p><label for="rolecoster-reassign">';
		/* translators: %s: number of users. */
		echo esc_html( sprintf( _n( 'Move its %s user to:', 'Move its %s users to:', $role['users'], 'role-coster' ), number_format_i18n( $role['users'] ) ) );
		echo '</label> <select id="rolecoster-reassign" name="reassign">';
		foreach ( $roles as $other ) {
			// Promoting a whole group to Administrator belongs on the Users screen, one person at a time.
			if ( $other['slug'] !== $slug && 'administrator' !== $other['slug'] ) {
				printf(
					'<option value="%s" %s>%s</option>',
					esc_attr( $other['slug'] ),
					selected( $other['slug'], get_option( 'default_role' ), false ),
					esc_html( $other['name'] )
				);
			}
		}
		echo '</select></p>';
		submit_button( __( 'Delete role', 'role-coster' ), 'delete', 'rolecoster_delete' );
		echo '</form>';
	}

	/**
	 * Print a nonce field without an id attribute, so several forms can share a page.
	 *
	 * @param string $action Nonce action.
	 */
	private function nonce_field( $action ) {
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $action ) ) . '">';
	}

	/**
	 * Search box and risk filter above a list of capabilities.
	 */
	private function render_toolbar() {
		$filters = array(
			''         => __( 'All', 'role-coster' ),
			'low'      => __( 'Low', 'role-coster' ),
			'medium'   => __( 'Medium', 'role-coster' ),
			'high'     => __( 'High', 'role-coster' ),
			'critical' => __( 'Critical', 'role-coster' ),
		);

		echo '<div class="rolecoster-toolbar">';
		printf(
			'<input type="search" id="rolecoster-cap-search" class="regular-text" autocomplete="off" placeholder="%1$s" aria-label="%1$s">',
			esc_attr__( 'Search capabilities, e.g. "publish" or "password"', 'role-coster' )
		);
		echo '<div class="rolecoster-filters" role="group" aria-label="' . esc_attr__( 'Filter by risk', 'role-coster' ) . '">';
		foreach ( $filters as $risk => $label ) {
			printf(
				'<button type="button" class="rolecoster-filter%s" data-risk="%s" aria-pressed="%s">%s%s</button>',
				'' === $risk ? ' is-on' : '',
				esc_attr( $risk ),
				'' === $risk ? 'true' : 'false',
				'' === $risk ? '' : '<span class="rolecoster-dot rolecoster-dot--' . esc_attr( $risk ) . '"></span>',
				esc_html( $label )
			);
		}
		echo '</div><span class="rolecoster-count" id="rolecoster-count" aria-live="polite"></span></div>';
		echo '<p class="rolecoster-none" id="rolecoster-none" hidden>' . esc_html__( 'No capabilities match. Try a different word, or clear the filter.', 'role-coster' ) . '</p>';
	}

	/**
	 * Capabilities tab: every capability on the site, searchable, with explanations.
	 */
	private function render_caps() {
		$holders = array();
		$labels  = $this->capabilities->groups();
		$risks   = $this->capabilities->risks();

		foreach ( $this->roles->all() as $role ) {
			foreach ( $role['caps'] as $cap ) {
				$holders[ $cap ][] = $role['name'];
			}
		}

		echo '<p class="description">' . esc_html__( 'Every capability on this site, in plain language. Search by name or by what you want to allow, then select one for the full explanation.', 'role-coster' ) . '</p>';
		echo '<div class="rolecoster-layout"><div class="rolecoster-main">';

		$this->render_toolbar();

		foreach ( $this->group_caps( $this->all_caps() ) as $group => $caps ) {
			printf(
				'<section class="rolecoster-group rolecoster-ref-group"><h2 data-group="%s">%s <span class="rolecoster-ref-group__count">%s</span></h2><div class="rolecoster-ref-list">',
				esc_attr( $group ),
				esc_html( $labels[ $group ] ),
				esc_html( number_format_i18n( count( $caps ) ) )
			);

			foreach ( $caps as $cap ) {
				$entry = $this->capabilities->describe( $cap );

				printf(
					'<button type="button" class="rolecoster-cap rolecoster-ref" data-cap="%1$s" data-risk="%2$s" aria-controls="rolecoster-help" aria-pressed="false">',
					esc_attr( $cap ),
					esc_attr( $entry['risk'] )
				);
				printf(
					'<span class="rolecoster-dot rolecoster-dot--%s" title="%s"></span>',
					esc_attr( $entry['risk'] ),
					esc_attr( $risks[ $entry['risk'] ]['label'] )
				);
				printf(
					'<span class="rolecoster-ref__main"><span class="rolecoster-ref__head"><strong>%s</strong> <code>%s</code></span><span class="rolecoster-ref__what">%s</span></span>',
					esc_html( $entry['title'] ),
					esc_html( $cap ),
					esc_html( $entry['what'] )
				);

				echo '<span class="rolecoster-ref__roles">';
				if ( empty( $holders[ $cap ] ) ) {
					echo '<span class="rolecoster-ref__nobody">' . esc_html__( 'No role', 'role-coster' ) . '</span>';
				} else {
					foreach ( $holders[ $cap ] as $name ) {
						echo '<span class="rolecoster-chip-static">' . esc_html( $name ) . '</span>';
					}
				}
				echo '</span></button>';
			}

			echo '</div></section>';
		}

		echo '</div>';
		$this->render_help_panel();
		echo '</div>';
	}

	/**
	 * The guide sidebar shell; its contents are built in the browser.
	 */
	private function render_help_panel() {
		printf(
			'<aside class="rolecoster-help" id="rolecoster-help" aria-label="%s"><button type="button" class="rolecoster-help__close" aria-label="%s">&times;</button><div class="rolecoster-help__body" id="rolecoster-help-body" aria-live="polite"><noscript>%s</noscript></div></aside>',
			esc_attr__( 'Capability guide', 'role-coster' ),
			esc_attr__( 'Close guide', 'role-coster' ),
			esc_html__( 'Turn on JavaScript to see an explanation of each capability here.', 'role-coster' )
		);
	}

	/**
	 * Access rules overview.
	 */
	private function render_rules() {
		$all = $this->scopes->all();

		echo '<p class="description">' . esc_html__( 'An access rule lets a role or a single user work on specific pages or posts. Turn on "nothing else" to block all other content for them.', 'role-coster' ) . '</p>';

		printf(
			'<p><a href="%s" class="button button-primary">%s</a></p>',
			esc_url(
				$this->url(
					array(
						'tab'  => 'rules',
						'view' => 'new',
					)
				)
			),
			esc_html__( 'Add rule', 'role-coster' )
		);

		if ( ! $all ) {
			echo '<p>' . esc_html__( 'No rules yet. Everyone has exactly what their role gives them.', 'role-coster' ) . '</p>';
			return;
		}

		echo '<table class="wp-list-table widefat striped rolecoster-table"><thead><tr>';
		foreach ( array( __( 'Applies to', 'role-coster' ), __( 'Content', 'role-coster' ), __( 'May', 'role-coster' ), __( 'Everything else', 'role-coster' ), __( 'Access ends', 'role-coster' ), '' ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $all as $subject => $scope ) {
			$edit   = $this->url(
				array(
					'tab'     => 'rules',
					'subject' => $subject,
				)
			);
			$delete = wp_nonce_url(
				add_query_arg(
					array(
						'action'  => 'rolecoster_delete_rule',
						'subject' => $subject,
					),
					admin_url( 'admin-post.php' )
				),
				'rolecoster_delete_rule_' . $subject
			);

			echo '<tr>';
			printf( '<td><strong><a href="%s">%s</a></strong></td>', esc_url( $edit ), esc_html( $this->scopes->label( $subject ) ) );

			echo '<td>';
			if ( ! $scope['post_ids'] ) {
				echo '<em>' . esc_html__( 'Nothing listed', 'role-coster' ) . '</em>';
			}
			foreach ( $scope['post_ids'] as $post_id ) {
				printf(
					'<a class="rolecoster-chip" href="%s">%s</a> ',
					esc_url( (string) get_edit_post_link( $post_id ) ),
					esc_html( get_the_title( $post_id ) . ' #' . $post_id )
				);
			}
			if ( $scope['children'] ) {
				echo '<span class="description">' . esc_html__( '+ child pages', 'role-coster' ) . '</span>';
			}
			echo '</td>';

			echo '<td>' . esc_html( implode( ', ', array_map( array( $this, 'action_label' ), $scope['actions'] ) ) ) . '</td>';
			echo '<td>' . ( $scope['lockdown'] ? '<span class="rolecoster-tag rolecoster-tag--lock">' . esc_html__( 'Blocked', 'role-coster' ) . '</span>' : esc_html__( 'As their role allows', 'role-coster' ) ) . '</td>';

			echo '<td>';
			if ( ! $scope['expires'] ) {
				esc_html_e( 'Never', 'role-coster' );
			} else {
				echo esc_html( $this->scopes->expiry_text( $scope, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) );

				if ( $this->scopes->is_expired( $scope ) ) {
					echo ' <span class="rolecoster-tag rolecoster-tag--lock">' . esc_html__( 'Expired', 'role-coster' ) . '</span>';
				}
			}
			echo '</td>';
			printf(
				'<td><a href="%s">%s</a> | <a href="%s" class="rolecoster-confirm submitdelete">%s</a></td>',
				esc_url( $edit ),
				esc_html__( 'Edit', 'role-coster' ),
				esc_url( $delete ),
				esc_html__( 'Delete', 'role-coster' )
			);
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Add / edit form for one rule.
	 *
	 * @param string $subject Subject key when editing, empty for a new rule.
	 */
	private function render_rule_form( $subject ) {
		$parsed = '' !== $subject ? $this->scopes->parse_subject( $subject ) : null;

		if ( is_wp_error( $parsed ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $parsed->get_error_message() ) . '</p></div>';
			return;
		}

		$scope = $parsed ? $this->scopes->get( $parsed['key'] ) : null;
		$scope = $scope ? $scope : $this->scopes->sanitize( array() );

		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( $this->url( array( 'tab' => 'rules' ) ) ), esc_html__( 'All rules', 'role-coster' ) );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="rolecoster_save_rule">';
		$this->nonce_field( 'rolecoster_save_rule' );

		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'Applies to', 'role-coster' ) . '</th><td>';
		if ( $parsed ) {
			echo '<input type="hidden" name="subject" value="' . esc_attr( $parsed['key'] ) . '">';
			echo '<strong>' . esc_html( $this->scopes->label( $parsed['key'] ) ) . '</strong>';
		} else {
			echo '<fieldset><p><label><input type="radio" name="subject_type" value="role" checked> ' . esc_html__( 'Everyone with the role', 'role-coster' ) . '</label> ';
			echo '<select name="subject_role" aria-label="' . esc_attr__( 'Role', 'role-coster' ) . '">';
			foreach ( $this->roles->all() as $role ) {
				if ( 'administrator' !== $role['slug'] ) {
					printf( '<option value="%s">%s</option>', esc_attr( $role['slug'] ), esc_html( $role['name'] ) );
				}
			}
			echo '</select></p>';
			echo '<p><label><input type="radio" name="subject_type" value="user"> ' . esc_html__( 'One user', 'role-coster' ) . '</label> ';
			echo '<input type="text" name="subject_user" class="regular-text" placeholder="' . esc_attr__( 'Username or email', 'role-coster' ) . '" aria-label="' . esc_attr__( 'Username or email', 'role-coster' ) . '"></p></fieldset>';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="rolecoster-search">' . esc_html__( 'Pages and posts', 'role-coster' ) . '</label></th><td>';
		echo '<div class="rolecoster-picker">';
		echo '<ul class="rolecoster-picked" id="rolecoster-picked">';
		foreach ( $scope['post_ids'] as $post_id ) {
			printf(
				'<li><input type="hidden" name="post_ids[]" value="%1$d"><span>%2$s</span> <button type="button" class="button-link rolecoster-remove" aria-label="%3$s">&times;</button></li>',
				(int) $post_id,
				esc_html( get_the_title( $post_id ) . ' #' . $post_id ),
				esc_attr__( 'Remove', 'role-coster' )
			);
		}
		echo '</ul>';
		echo '<input type="search" id="rolecoster-search" class="regular-text" autocomplete="off" placeholder="' . esc_attr__( 'Search by title…', 'role-coster' ) . '">';
		echo '<ul class="rolecoster-results" id="rolecoster-results" hidden></ul>';
		echo '</div>';
		echo '<p><label for="rolecoster-ids">' . esc_html__( 'Or add by ID:', 'role-coster' ) . '</label> <input type="text" id="rolecoster-ids" name="post_ids_text" class="regular-text" placeholder="42, 57"></p>';
		echo '<p><label><input type="checkbox" name="children" value="1" ' . checked( $scope['children'], true, false ) . '> ' . esc_html__( 'Include child pages of the pages above', 'role-coster' ) . '</label></p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'They may', 'role-coster' ) . '</th><td><fieldset>';
		foreach ( Scopes::ACTIONS as $action ) {
			printf(
				'<label class="rolecoster-inline"><input type="checkbox" name="actions[]" value="%s" %s> %s</label>',
				esc_attr( $action ),
				checked( in_array( $action, $scope['actions'], true ), true, false ),
				esc_html( $this->action_label( $action ) )
			);
		}
		echo '</fieldset></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Everything else', 'role-coster' ) . '</th><td>';
		echo '<label><input type="checkbox" name="lockdown" value="1" ' . checked( $scope['lockdown'], true, false ) . '> ' . esc_html__( 'Nothing else: block all other posts and pages, and creating new ones', 'role-coster' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Leave unticked to add these pages on top of what the role already allows.', 'role-coster' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="rolecoster-expires">' . esc_html__( 'Access ends', 'role-coster' ) . '</label></th><td>';
		printf(
			'<input type="datetime-local" id="rolecoster-expires" name="expires" value="%s">',
			esc_attr( $this->scopes->expiry_text( $scope, 'Y-m-d\TH:i' ) )
		);
		if ( $this->scopes->is_expired( $scope ) ) {
			echo ' <span class="rolecoster-tag rolecoster-tag--lock">' . esc_html__( 'Expired', 'role-coster' ) . '</span>';
		}
		echo '<p class="description">';
		/* translators: %s: timezone name, e.g. Europe/Zagreb. */
		echo esc_html( sprintf( __( 'Optional. Leave empty for no end date. Times are in the site timezone (%s).', 'role-coster' ), wp_timezone_string() ) );
		echo '<br>' . esc_html__( 'After this moment the pages above can no longer be edited through this rule. "Nothing else" stays in force until you delete the rule.', 'role-coster' );
		echo '</p></td></tr>';

		echo '</tbody></table>';

		submit_button( __( 'Save rule', 'role-coster' ) );
		echo '</form>';
	}

	/**
	 * One-line description of a scope for the roles table.
	 *
	 * @param array $scope Scope.
	 * @return string
	 */
	private function summary( array $scope ) {
		$count = count( $scope['post_ids'] );

		/* translators: %s: number of items. */
		$text = sprintf( _n( '%s item', '%s items', $count, 'role-coster' ), number_format_i18n( $count ) );

		if ( $scope['lockdown'] ) {
			$text .= ' ' . __( '(nothing else)', 'role-coster' );
		}

		if ( $this->scopes->is_expired( $scope ) ) {
			$text .= ' ' . __( '(expired)', 'role-coster' );
		}

		return $text;
	}

	/**
	 * Translated label for a scope action.
	 *
	 * @param string $action Action key.
	 * @return string
	 */
	private function action_label( $action ) {
		$labels = array(
			'edit'    => __( 'Edit', 'role-coster' ),
			'publish' => __( 'Publish', 'role-coster' ),
			'delete'  => __( 'Delete', 'role-coster' ),
		);

		return isset( $labels[ $action ] ) ? $labels[ $action ] : $action;
	}

	/**
	 * Sort capabilities into groups for the checklist, in display order.
	 *
	 * @param string[] $caps Capability names.
	 * @return array<string, string[]> Group key => capability names.
	 */
	private function group_caps( array $caps ) {
		$groups = array_fill_keys( array_keys( $this->capabilities->groups() ), array() );

		foreach ( $this->capabilities->sort( $caps ) as $cap ) {
			$groups[ $this->capabilities->group_of( $cap ) ][] = $cap;
		}

		return array_filter( $groups );
	}

	/**
	 * Shared gate for every form handler.
	 *
	 * @param string $nonce_action Nonce action to verify.
	 */
	private function guard( $nonce_action ) {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to manage roles.', 'role-coster' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( $nonce_action );
	}

	/**
	 * Store a notice and go back to the screen.
	 *
	 * @param true|WP_Error         $result  Service result.
	 * @param string                $success Message when it worked.
	 * @param array<string, string> $ok_args Query arguments on success.
	 * @param array<string, string> $ko_args Query arguments on failure.
	 */
	private function finish( $result, $success, array $ok_args = array(), array $ko_args = array() ) {
		$failed = is_wp_error( $result );

		set_transient(
			'rolecoster_notice_' . get_current_user_id(),
			array(
				'type'    => $failed ? 'error' : 'success',
				'message' => $failed ? $result->get_error_message() : $success,
			),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( $this->url( $failed ? $ko_args : $ok_args ) );
		exit;
	}

	/**
	 * Read a string field from a submitted form. Call guard() first.
	 *
	 * @param string $key Field name.
	 * @return string
	 */
	private function field( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- verified in guard().
		return isset( $_REQUEST[ $key ] ) && is_scalar( $_REQUEST[ $key ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : '';
	}

	/**
	 * Read a list field from a submitted form. Call guard() first.
	 *
	 * @param string $key Field name.
	 * @return string[]
	 */
	private function fields( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- verified in guard().
		return isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST[ $key ] ) ) : array();
	}

	/**
	 * Handle: add a role.
	 */
	public function handle_create_role() {
		$this->guard( 'rolecoster_create_role' );

		$name = $this->field( 'role_name' );
		$slug = sanitize_key( $this->field( 'role_slug' ) );
		$slug = '' !== $slug ? $slug : str_replace( '-', '_', sanitize_title( $name ) );

		$this->finish(
			$this->roles->create( $slug, $name, $this->field( 'clone' ) ),
			/* translators: %s: role name. */
			sprintf( __( 'Role "%s" added. Choose its capabilities below.', 'role-coster' ), $name ),
			array( 'role' => $slug )
		);
	}

	/**
	 * Handle: rename a role.
	 */
	public function handle_rename_role() {
		$slug = sanitize_key( $this->field( 'role' ) );
		$this->guard( 'rolecoster_rename_role_' . $slug );

		$this->finish(
			$this->roles->rename( $slug, $this->field( 'role_name' ) ),
			__( 'Role renamed.', 'role-coster' ),
			array( 'role' => $slug ),
			array( 'role' => $slug )
		);
	}

	/**
	 * Handle: save a role's capabilities.
	 */
	public function handle_save_role() {
		$slug = sanitize_key( $this->field( 'role' ) );
		$this->guard( 'rolecoster_save_role_' . $slug );

		// Names are normalised by Roles, which keeps existing ones such as "NextGEN Manage gallery" intact.
		$caps = array_filter( array_map( 'trim', array_merge( $this->fields( 'caps' ), explode( ',', $this->field( 'new_caps' ) ) ) ) );

		// Never let someone remove their own access to this screen.
		if ( in_array( $slug, wp_get_current_user()->roles, true ) && ! in_array( self::capability(), $caps, true ) ) {
			$result = new WP_Error(
				'rolecoster_self_lockout',
				/* translators: %s: capability name. */
				sprintf( __( 'This is your own role. It has to keep "%s", or you would lock yourself out of this screen.', 'role-coster' ), self::capability() )
			);
		} else {
			$result = $this->roles->set_caps( $slug, $caps );
		}

		$this->finish( $result, __( 'Capabilities saved.', 'role-coster' ), array( 'role' => $slug ), array( 'role' => $slug ) );
	}

	/**
	 * Handle: delete a role.
	 */
	public function handle_delete_role() {
		$slug = sanitize_key( $this->field( 'role' ) );
		$this->guard( 'rolecoster_delete_role_' . $slug );

		if ( in_array( $slug, wp_get_current_user()->roles, true ) ) {
			$result = new WP_Error( 'rolecoster_self_lockout', __( 'You cannot delete a role you hold yourself.', 'role-coster' ) );
		} else {
			$result = $this->roles->delete( $slug, $this->field( 'reassign' ) );
		}

		$this->finish( $result, __( 'Role deleted.', 'role-coster' ), array(), array( 'role' => $slug ) );
	}

	/**
	 * Handle: create or update a rule.
	 */
	public function handle_save_rule() {
		$this->guard( 'rolecoster_save_rule' );

		$subject = $this->field( 'subject' );

		if ( '' === $subject ) {
			if ( 'user' === $this->field( 'subject_type' ) ) {
				$ref  = $this->field( 'subject_user' );
				$user = get_user_by( 'login', $ref );
				$user = $user ? $user : get_user_by( 'email', $ref );

				$subject = 'user:' . ( $user ? $user->ID : 0 );
			} else {
				$subject = 'role:' . sanitize_key( $this->field( 'subject_role' ) );
			}
		}

		$lockdown = '' !== $this->field( 'lockdown' );
		$parsed   = $this->scopes->parse_subject( $subject );
		$is_me    = ! is_wp_error( $parsed ) && $this->portability->applies_to( $parsed['key'], get_current_user_id() );
		$back     = array( 'tab' => 'rules' );

		if ( is_wp_error( $parsed ) ) {
			$result = $parsed;
		} elseif ( $lockdown && $is_me ) {
			$result = new WP_Error( 'rolecoster_self_lockout', __( 'That rule would apply to you and block your own access to the rest of the site.', 'role-coster' ) );
		} elseif ( $is_me && ! current_user_can( 'manage_options' ) ) {
			$result = new WP_Error( 'rolecoster_self_rule', __( 'That rule would apply to you. Ask a site administrator to change your own access.', 'role-coster' ) );
		} else {
			$subject = $parsed['key'];
			$result = $this->scopes->set(
				$subject,
				array(
					'post_ids' => array_merge( $this->fields( 'post_ids' ), wp_parse_id_list( $this->field( 'post_ids_text' ) ) ),
					'actions'  => $this->fields( 'actions' ),
					'children' => '' !== $this->field( 'children' ),
					'lockdown' => $lockdown,
					'expires'  => $this->field( 'expires' ),
				)
			);
		}

		// On failure, return to the form the user came from.
		$retry = '' !== $this->field( 'subject' ) ? array( 'subject' => $subject ) : array( 'view' => 'new' );

		$this->finish( $result, __( 'Rule saved.', 'role-coster' ), $back, $back + $retry );
	}

	/**
	 * Handle: delete a rule.
	 */
	public function handle_delete_rule() {
		$subject = $this->field( 'subject' );
		$this->guard( 'rolecoster_delete_rule_' . $subject );

		$this->scopes->delete( $subject );
		$this->finish( true, __( 'Rule deleted.', 'role-coster' ), array( 'tab' => 'rules' ) );
	}

	/**
	 * Handle: reset a built-in role.
	 */
	public function handle_reset_role() {
		$slug = sanitize_key( $this->field( 'role' ) );
		$this->guard( 'rolecoster_reset_role_' . $slug );

		$this->finish(
			$this->roles->reset( $slug ),
			__( 'Role reset to WordPress defaults.', 'role-coster' ),
			array( 'role' => $slug ),
			array( 'role' => $slug )
		);
	}

	/**
	 * Handle: download the configuration as a JSON file.
	 */
	public function handle_export() {
		$this->guard( 'rolecoster_export' );

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="role-coster-' . gmdate( 'Y-m-d' ) . '.json"' );

		echo wp_json_encode( $this->portability->export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON file download, not HTML.
		exit;
	}

	/**
	 * Handle: import a configuration file.
	 */
	public function handle_import() {
		$this->guard( 'rolecoster_import' );

		$back   = array( 'tab' => 'tools' );
		$dry    = '' !== $this->field( 'dry_run' );
		$result = new WP_Error( 'rolecoster_no_file', __( 'Choose a Role-Coster export file first.', 'role-coster' ) );

		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- nonce verified in guard(); the path is only checked and read, the contents are validated by the importer.
		if ( isset( $_FILES['rolecoster_file']['tmp_name'], $_FILES['rolecoster_file']['size'] ) && is_uploaded_file( $_FILES['rolecoster_file']['tmp_name'] ) ) {
			if ( (int) $_FILES['rolecoster_file']['size'] > MB_IN_BYTES ) {
				$result = new WP_Error( 'rolecoster_big_file', __( 'That file is too large to be a Role-Coster export.', 'role-coster' ) );
			} else {
				$data   = json_decode( (string) file_get_contents( $_FILES['rolecoster_file']['tmp_name'] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local uploaded file.
				$result = $this->portability->import( $data, $dry, get_current_user_id() );
			}
		}
		// phpcs:enable

		if ( is_wp_error( $result ) ) {
			$this->finish( $result, '', $back, $back );
		}

		$this->finish( true, $this->portability->summary( $result, $dry ), $back );
	}

	/**
	 * Small coloured labels saying how many risky capabilities a role holds.
	 *
	 * @param string[] $caps The role's capabilities.
	 * @return string Escaped HTML.
	 */
	private function risk_badges( array $caps ) {
		$risky = $this->capabilities->risky( $caps );
		$html  = '';

		if ( $risky['critical'] ) {
			$html .= sprintf(
				'<span class="rolecoster-tag rolecoster-tag--lock" title="%s">%s</span> ',
				esc_attr( implode( ', ', $risky['critical'] ) ),
				/* translators: %s: number of capabilities. */
				esc_html( sprintf( __( '%s critical', 'role-coster' ), number_format_i18n( count( $risky['critical'] ) ) ) )
			);
		}

		if ( $risky['high'] ) {
			$html .= sprintf(
				'<span class="rolecoster-tag rolecoster-tag--high" title="%s">%s</span>',
				esc_attr( implode( ', ', $risky['high'] ) ),
				/* translators: %s: number of capabilities. */
				esc_html( sprintf( __( '%s high', 'role-coster' ), number_format_i18n( count( $risky['high'] ) ) ) )
			);
		}

		return '' !== $html ? $html : '<span class="rolecoster-tag rolecoster-tag--ok">' . esc_html__( 'Low', 'role-coster' ) . '</span>';
	}

	/**
	 * Point out roles other than Administrator that hold critical capabilities.
	 *
	 * @param array $roles All roles.
	 */
	private function render_risk_notice( array $roles ) {
		$items = array();

		foreach ( $roles as $role ) {
			$critical = $this->capabilities->risky( $role['caps'] )['critical'];

			if ( 'administrator' !== $role['slug'] && $critical && $role['users'] > 0 ) {
				$items[] = sprintf(
					/* translators: 1: role name, 2: number of users, 3: comma-separated capability names. */
					_n( '%1$s (%2$s user) can: %3$s', '%1$s (%2$s users) can: %3$s', $role['users'], 'role-coster' ),
					$role['name'],
					number_format_i18n( $role['users'] ),
					implode( ', ', $critical )
				);
			}
		}

		if ( ! $items ) {
			return;
		}

		echo '<div class="rolecoster-risknote"><strong>' . esc_html__( 'Worth a look: critical capabilities outside the Administrator role', 'role-coster' ) . '</strong><ul>';
		foreach ( $items as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		printf(
			'</ul><p><a href="%s">%s</a></p></div>',
			esc_url(
				$this->url( array( 'tab' => 'caps' ) )
			),
			esc_html__( 'See what each capability allows', 'role-coster' )
		);
	}

	/**
	 * "Test access" box: ask whether a user may edit, publish or delete a post, and why.
	 */
	private function render_tester() {
		$who  = $this->query( 'test_user' );
		$what = absint( $this->query( 'test_post' ) );

		echo '<h2 id="rolecoster-test">' . esc_html__( 'Test access', 'role-coster' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Check what a particular person can do with a page or post, and see the reason. Nothing is changed.', 'role-coster' ) . '</p>';

		echo '<form method="get" action="' . esc_url( admin_url( 'users.php' ) ) . '#rolecoster-test" class="rolecoster-tester">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><input type="hidden" name="tab" value="rules">';
		printf(
			'<label>%s <input type="text" name="test_user" value="%s" class="regular-text" placeholder="%s" required></label> ',
			esc_html__( 'User', 'role-coster' ),
			esc_attr( $who ),
			esc_attr__( 'Username or email', 'role-coster' )
		);
		printf(
			'<label>%s <input type="number" name="test_post" value="%s" class="small-text" min="1" required></label> ',
			esc_html__( 'Page or post ID', 'role-coster' ),
			esc_attr( $what ? (string) $what : '' )
		);
		echo '<button type="submit" class="button">' . esc_html__( 'Test', 'role-coster' ) . '</button></form>';

		if ( '' === $who || ! $what ) {
			return;
		}

		$user = get_user_by( 'login', $who );
		$user = $user ? $user : get_user_by( 'email', $who );
		$post = get_post( $what );

		if ( ! $user || ! $post ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( ! $user ? __( 'That user does not exist.', 'role-coster' ) : __( 'There is no page or post with that ID.', 'role-coster' ) ) . '</p></div>';
			return;
		}

		echo '<table class="wp-list-table widefat striped rolecoster-table rolecoster-verdicts"><caption>';
		echo esc_html(
			sprintf(
				/* translators: 1: user display name, 2: post title, 3: post type, 4: post ID. */
				__( '%1$s and "%2$s" (%3$s #%4$d)', 'role-coster' ),
				$user->display_name,
				get_the_title( $post ),
				$post->post_type,
				$post->ID
			)
		);
		echo '</caption><tbody>';

		foreach ( Scopes::ACTIONS as $action ) {
			$verdict = $this->enforcer->explain( $user->ID, $post->ID, $action );

			printf(
				'<tr><th scope="row">%s</th><td><span class="rolecoster-tag %s">%s</span></td><td>%s</td></tr>',
				esc_html( $this->action_label( $action ) ),
				$verdict['allowed'] ? 'rolecoster-tag--ok' : 'rolecoster-tag--lock',
				$verdict['allowed'] ? esc_html__( 'Allowed', 'role-coster' ) : esc_html__( 'Denied', 'role-coster' ),
				esc_html( $verdict['reason'] )
			);
		}

		echo '</tbody></table>';
	}

	/**
	 * Tools tab: export, import, and a word about who makes the plugin.
	 */
	private function render_tools() {
		echo '<div class="rolecoster-cards">';

		echo '<section class="rolecoster-card"><h2>' . esc_html__( 'Export', 'role-coster' ) . '</h2>';
		echo '<p>' . esc_html__( 'Download every role, its capabilities and all access rules as one file. Use it as a backup before experimenting, or to set up another site the same way.', 'role-coster' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="rolecoster_export">';
		$this->nonce_field( 'rolecoster_export' );
		submit_button( __( 'Download export file', 'role-coster' ), 'primary', 'rolecoster_export_submit', false );
		echo '</form></section>';

		echo '<section class="rolecoster-card"><h2>' . esc_html__( 'Import', 'role-coster' ) . '</h2>';
		echo '<p>' . esc_html__( 'Apply an export file to this site. Roles in the file are created or updated to match; nothing is ever deleted. Rules find their pages by address, so the file works across sites where page IDs differ.', 'role-coster' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="rolecoster_import">';
		$this->nonce_field( 'rolecoster_import' );
		echo '<p><input type="file" name="rolecoster_file" accept=".json,application/json" required aria-label="' . esc_attr__( 'Export file', 'role-coster' ) . '"></p>';
		echo '<p><label><input type="checkbox" name="dry_run" value="1" checked> ' . esc_html__( 'Preview only: show what would change without changing it', 'role-coster' ) . '</label></p>';
		submit_button( __( 'Import', 'role-coster' ), 'secondary', 'rolecoster_import_submit', false );
		echo '</form></section>';

		echo '<section class="rolecoster-card rolecoster-card--about"><h2>' . esc_html__( 'About Role-Coster', 'role-coster' ) . '</h2>';
		echo '<p>' . esc_html__( 'Role-Coster is free and built by Ivan Popov at IvanLabs. If it saved you time, a review on WordPress.org helps other people find it.', 'role-coster' ) . '</p>';
		echo '<p>' . esc_html__( 'IvanLabs advises teams that run revenue-critical web platforms: platform audits, and oversight of migrations and redesigns so they do not cost search visibility or stability. More WordPress tools and field notes are collected on the IvanLabs site.', 'role-coster' ) . '</p>';
		printf(
			'<p><a class="button button-primary" href="%s" target="_blank" rel="noopener">%s</a> <a class="button" href="%s" target="_blank" rel="noopener">%s</a></p>',
			esc_url( $this->ivanlabs_url( 'tools-tab' ) ),
			esc_html__( 'WordPress tools and notes from IvanLabs', 'role-coster' ),
			esc_url( 'https://wordpress.org/support/plugin/role-coster/reviews/#new-post' ),
			esc_html__( 'Leave a review', 'role-coster' )
		);
		echo '</section></div>';
	}

	/**
	 * Link to IvanLabs, tagged so visits from the plugin can be told apart.
	 *
	 * @param string $placement Where the link is shown.
	 * @return string
	 */
	private function ivanlabs_url( $placement ) {
		return add_query_arg(
			array(
				'utm_source'   => 'role-coster',
				'utm_medium'   => 'plugin',
				'utm_campaign' => $placement,
			),
			'https://ivanlabs.com/wordpress/'
		);
	}

	/**
	 * Extra links under the plugin on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @param string   $file  Plugin file the row is for.
	 * @return string[]
	 */
	public function row_meta( $links, $file ) {
		if ( plugin_basename( PLUGIN_FILE ) === $file ) {
			$links[] = '<a href="' . esc_url( $this->ivanlabs_url( 'plugins-screen' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'More from IvanLabs', 'role-coster' ) . '</a>';
		}

		return $links;
	}

	/**
	 * Replace the admin footer line on this plugin's screen only.
	 *
	 * @param string $text Default footer text.
	 * @return string
	 */
	public function footer_text( $text ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || 'users_page_' . self::PAGE !== $screen->id ) {
			return $text;
		}

		return sprintf(
			/* translators: %s: link to IvanLabs. */
			esc_html__( 'Role-Coster is made by %s.', 'role-coster' ),
			'<a href="' . esc_url( $this->ivanlabs_url( 'admin-footer' ) ) . '" target="_blank" rel="noopener">IvanLabs</a>'
		);
	}
}
