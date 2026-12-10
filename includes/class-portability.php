<?php
/**
 * Export and import of roles and access rules.
 *
 * @package RoleCoster
 */

namespace RoleCoster;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Moves a configuration between sites as plain data.
 *
 * Two things differ from site to site and are therefore not exported as raw
 * IDs: posts are identified by type and address (their ID is kept only as a
 * fallback), and users by login name.
 *
 * Importing never deletes anything. Roles in the file are created or updated;
 * roles and rules that are not in the file are left alone.
 */
class Portability {

	const FORMAT = 'role-coster';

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
	 * Constructor.
	 *
	 * @param Roles  $roles  Role service.
	 * @param Scopes $scopes Scope service.
	 */
	public function __construct( Roles $roles, Scopes $scopes ) {
		$this->roles  = $roles;
		$this->scopes = $scopes;
	}

	/**
	 * Build the export.
	 *
	 * @return array
	 */
	public function export() {
		$roles = array();
		$rules = array();

		foreach ( $this->roles->all() as $slug => $role ) {
			$roles[ $slug ] = array(
				'name'         => $role['name'],
				'capabilities' => $role['caps'],
			);
		}

		foreach ( $this->scopes->all() as $subject => $scope ) {
			list( $type, $id ) = explode( ':', $subject, 2 );

			if ( 'user' === $type ) {
				$user = get_userdata( (int) $id );

				if ( ! $user ) {
					continue;
				}

				$subject = 'user:' . $user->user_login;
			}

			$posts = array();

			foreach ( $scope['post_ids'] as $post_id ) {
				$post = get_post( $post_id );

				if ( $post ) {
					$posts[] = array(
						'id'   => $post->ID,
						'type' => $post->post_type,
						'path' => is_post_type_hierarchical( $post->post_type ) ? get_page_uri( $post ) : $post->post_name,
					);
				}
			}

			$rules[] = array(
				'subject'  => $subject,
				'posts'    => $posts,
				'children' => $scope['children'],
				'actions'  => $scope['actions'],
				'lockdown' => $scope['lockdown'],
				'expires'  => $scope['expires'] ? gmdate( 'c', $scope['expires'] ) : null,
			);
		}

		return array(
			'format'   => self::FORMAT,
			'version'  => VERSION,
			'exported' => gmdate( 'c' ),
			'site'     => home_url(),
			'roles'    => $roles,
			'rules'    => $rules,
		);
	}

	/**
	 * Apply an export to this site.
	 *
	 * @param mixed $data            Decoded export.
	 * @param bool  $dry_run         Report what would happen without changing anything.
	 * @param int   $protect_user_id A user who must not be locked down by the import, usually the person running it.
	 * @return array{created: string[], updated: string[], rules: string[], warnings: string[]}|WP_Error
	 */
	public function import( $data, $dry_run = false, $protect_user_id = 0 ) {
		if ( ! is_array( $data ) || ! isset( $data['format'] ) || self::FORMAT !== $data['format'] ) {
			return new WP_Error( 'rolecoster_bad_file', __( 'This is not a Role-Coster export file.', 'role-coster' ) );
		}

		$report = array(
			'created'  => array(),
			'updated'  => array(),
			'rules'    => array(),
			'warnings' => array(),
		);

		$roles = isset( $data['roles'] ) && is_array( $data['roles'] ) ? $data['roles'] : array();
		$rules = isset( $data['rules'] ) && is_array( $data['rules'] ) ? $data['rules'] : array();

		foreach ( $roles as $slug => $role ) {
			$slug = sanitize_key( $slug );
			$name = isset( $role['name'] ) ? sanitize_text_field( $role['name'] ) : $slug;
			// Names are normalised by Roles, which keeps those that already exist here intact.
			$caps = isset( $role['capabilities'] ) && is_array( $role['capabilities'] ) ? array_map( 'sanitize_text_field', array_filter( $role['capabilities'], 'is_scalar' ) ) : array();

			if ( '' === $slug ) {
				continue;
			}

			if ( ! $this->roles->exists( $slug ) ) {
				$report['created'][] = $slug;

				if ( ! $dry_run ) {
					$this->note( $report, $this->roles->create( $slug, $name ) );
					$this->note( $report, $this->roles->set_caps( $slug, $caps ) );
				}

				continue;
			}

			// The administrator role keeps its essential capabilities whatever the file says.
			if ( 'administrator' === $slug ) {
				$caps = array_values( array_unique( array_merge( $caps, Roles::PROTECTED_ADMIN_CAPS ) ) );
			}

			$current = $this->roles->all()[ $slug ];

			if ( $current['name'] === $name && ! array_diff( $caps, $current['caps'] ) && ! array_diff( $current['caps'], $caps ) ) {
				continue;
			}

			$report['updated'][] = $slug;

			if ( ! $dry_run ) {
				$this->note( $report, $this->roles->set_caps( $slug, $caps ) );
				$this->note( $report, $this->roles->rename( $slug, $name ) );
			}
		}

		foreach ( $rules as $rule ) {
			$subject = $this->resolve_subject( isset( $rule['subject'] ) ? (string) $rule['subject'] : '', $report, $dry_run );

			if ( '' === $subject ) {
				continue;
			}

			$lockdown = ! empty( $rule['lockdown'] );

			if ( $this->applies_to( $subject, $protect_user_id ) ) {
				if ( $lockdown ) {
					/* translators: %s: rule subject, e.g. "role:editor". */
					$report['warnings'][] = sprintf( __( 'Skipped the rule for %s: it would lock you out.', 'role-coster' ), $subject );
					continue;
				}

				// Only a site administrator may change rules that apply to themselves.
				if ( ! user_can( $protect_user_id, 'manage_options' ) ) {
					/* translators: %s: rule subject, e.g. "role:editor". */
					$report['warnings'][] = sprintf( __( 'Skipped the rule for %s: it applies to you.', 'role-coster' ), $subject );
					continue;
				}
			}

			$post_ids = array();

			foreach ( isset( $rule['posts'] ) && is_array( $rule['posts'] ) ? $rule['posts'] : array() as $ref ) {
				$post_id = $this->resolve_post( $ref );

				if ( $post_id ) {
					$post_ids[] = $post_id;
				} else {
					$report['warnings'][] = sprintf(
						/* translators: 1: page address, 2: rule subject. */
						__( 'Could not find "%1$s" on this site; left it out of the rule for %2$s.', 'role-coster' ),
						isset( $ref['path'] ) ? (string) $ref['path'] : '?',
						$subject
					);
				}
			}

			$expires = empty( $rule['expires'] ) ? 0 : (int) strtotime( (string) $rule['expires'] );

			$report['rules'][] = $subject;

			if ( ! $dry_run ) {
				$this->note(
					$report,
					$this->scopes->set(
						$subject,
						array(
							'post_ids' => $post_ids,
							'children' => ! empty( $rule['children'] ),
							'actions'  => isset( $rule['actions'] ) ? (array) $rule['actions'] : array( 'edit' ),
							'lockdown' => $lockdown,
							'expires'  => max( 0, $expires ),
						)
					)
				);
			}
		}

		return $report;
	}

	/**
	 * One-line summary of an import report.
	 *
	 * @param array $report  Report from import().
	 * @param bool  $dry_run Whether this was a preview.
	 * @return string
	 */
	public function summary( array $report, $dry_run ) {
		$text = sprintf(
			/* translators: 1: number of roles created, 2: number of roles updated, 3: number of rules saved. */
			$dry_run ? __( 'Preview only, nothing was changed. Would create %1$d role(s), update %2$d role(s) and save %3$d rule(s).', 'role-coster' ) : __( 'Import finished: %1$d role(s) created, %2$d role(s) updated, %3$d rule(s) saved.', 'role-coster' ),
			count( $report['created'] ),
			count( $report['updated'] ),
			count( $report['rules'] )
		);

		if ( $report['warnings'] ) {
			$text .= ' ' . implode( ' ', $report['warnings'] );
		}

		return $text;
	}

	/**
	 * Record a failed step as a warning.
	 *
	 * @param array          $report Report being built.
	 * @param true|\WP_Error $result Result of a service call.
	 */
	private function note( array &$report, $result ) {
		if ( is_wp_error( $result ) ) {
			$report['warnings'][] = $result->get_error_message();
		}
	}

	/**
	 * Turn an exported subject into one that exists on this site.
	 *
	 * @param string $subject Exported subject: "role:<slug>" or "user:<login>".
	 * @param array  $report  Report being built.
	 * @param bool   $dry_run Whether roles from the file have not actually been created.
	 * @return string Subject key, or an empty string when it cannot be resolved.
	 */
	private function resolve_subject( $subject, array &$report, $dry_run ) {
		$parts = explode( ':', $subject, 2 );

		if ( 2 === count( $parts ) && 'user' === $parts[0] ) {
			$user = get_user_by( 'login', $parts[1] );

			if ( $user ) {
				return 'user:' . $user->ID;
			}
		} elseif ( 2 === count( $parts ) && 'role' === $parts[0] ) {
			$slug = sanitize_key( $parts[1] );

			// In a preview, a role the same file would create counts as existing.
			if ( $this->roles->exists( $slug ) || ( $dry_run && in_array( $slug, $report['created'], true ) ) ) {
				return 'role:' . $slug;
			}
		}

		/* translators: %s: rule subject, e.g. "user:jane". */
		$report['warnings'][] = sprintf( __( 'Skipped the rule for %s: no such role or user on this site.', 'role-coster' ), $subject );

		return '';
	}

	/**
	 * Find the local post an exported reference points to.
	 *
	 * @param mixed $ref Exported reference: id, type and path.
	 * @return int Post ID, or 0.
	 */
	private function resolve_post( $ref ) {
		if ( ! is_array( $ref ) || empty( $ref['type'] ) || ! post_type_exists( (string) $ref['type'] ) ) {
			return 0;
		}

		$type = (string) $ref['type'];
		$path = isset( $ref['path'] ) ? (string) $ref['path'] : '';

		if ( '' !== $path ) {
			$found = is_post_type_hierarchical( $type )
				? get_page_by_path( $path, OBJECT, $type )
				: current(
					get_posts(
						array(
							'name'           => $path,
							'post_type'      => $type,
							'post_status'    => 'any',
							'posts_per_page' => 1,
						)
					)
				);

			if ( $found ) {
				return (int) $found->ID;
			}
		}

		// Same site, or a copy of it: the ID still points at the right thing.
		$post = isset( $ref['id'] ) ? get_post( (int) $ref['id'] ) : null;

		return $post && $post->post_type === $type && ( '' === $path || $post->post_name === basename( $path ) ) ? (int) $post->ID : 0;
	}

	/**
	 * Whether a subject covers a given user.
	 *
	 * @param string $subject Subject key.
	 * @param int    $user_id User ID.
	 * @return bool
	 */
	public function applies_to( $subject, $user_id ) {
		$user = $user_id ? get_userdata( $user_id ) : null;

		if ( ! $user ) {
			return false;
		}

		return 'user:' . $user->ID === $subject || ( 0 === strpos( $subject, 'role:' ) && in_array( substr( $subject, 5 ), $user->roles, true ) );
	}
}
