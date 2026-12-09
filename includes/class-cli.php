<?php
/**
 * WP-CLI commands.
 *
 * @package RoleCoster
 */

namespace RoleCoster;

use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Manage roles, capabilities and content access rules.
 *
 * ## EXAMPLES
 *
 *     # Let authors edit page 42 and nothing else.
 *     $ wp rolecoster rule set role:author --posts=42 --lockdown
 *
 *     # Ask why a user can or cannot edit something.
 *     $ wp rolecoster check jane edit 42
 */
class CLI {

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
	 * Enforcer.
	 *
	 * @var Enforcer
	 */
	private $enforcer;

	/**
	 * Capability reference.
	 *
	 * @var Capabilities
	 */
	private $capabilities;

	/**
	 * Export and import.
	 *
	 * @var Portability
	 */
	private $portability;

	/**
	 * Register the command tree.
	 *
	 * @param Roles        $roles        Role service.
	 * @param Scopes       $scopes       Scope service.
	 * @param Enforcer     $enforcer     Enforcer.
	 * @param Capabilities $capabilities Capability reference.
	 * @param Portability  $portability  Export and import.
	 */
	public static function register( Roles $roles, Scopes $scopes, Enforcer $enforcer, Capabilities $capabilities, Portability $portability ) {
		$cli               = new self();
		$cli->roles        = $roles;
		$cli->scopes       = $scopes;
		$cli->enforcer     = $enforcer;
		$cli->capabilities = $capabilities;
		$cli->portability  = $portability;

		WP_CLI::add_command( 'rolecoster role list', array( $cli, 'role_list' ) );
		WP_CLI::add_command( 'rolecoster role create', array( $cli, 'role_create' ) );
		WP_CLI::add_command( 'rolecoster role rename', array( $cli, 'role_rename' ) );
		WP_CLI::add_command( 'rolecoster role reset', array( $cli, 'role_reset' ) );
		WP_CLI::add_command( 'rolecoster role delete', array( $cli, 'role_delete' ) );
		WP_CLI::add_command( 'rolecoster audit', array( $cli, 'audit' ) );
		WP_CLI::add_command( 'rolecoster export', array( $cli, 'export' ) );
		WP_CLI::add_command( 'rolecoster import', array( $cli, 'import' ) );
		WP_CLI::add_command( 'rolecoster cap search', array( $cli, 'cap_search' ) );
		WP_CLI::add_command( 'rolecoster cap explain', array( $cli, 'cap_explain' ) );
		WP_CLI::add_command( 'rolecoster cap list', array( $cli, 'cap_list' ) );
		WP_CLI::add_command( 'rolecoster cap add', array( $cli, 'cap_add' ) );
		WP_CLI::add_command( 'rolecoster cap remove', array( $cli, 'cap_remove' ) );
		WP_CLI::add_command( 'rolecoster rule list', array( $cli, 'rule_list' ) );
		WP_CLI::add_command( 'rolecoster rule get', array( $cli, 'rule_get' ) );
		WP_CLI::add_command( 'rolecoster rule set', array( $cli, 'rule_set' ) );
		WP_CLI::add_command( 'rolecoster rule allow', array( $cli, 'rule_allow' ) );
		WP_CLI::add_command( 'rolecoster rule revoke', array( $cli, 'rule_revoke' ) );
		WP_CLI::add_command( 'rolecoster rule expire', array( $cli, 'rule_expire' ) );
		WP_CLI::add_command( 'rolecoster rule delete', array( $cli, 'rule_delete' ) );
		WP_CLI::add_command( 'rolecoster check', array( $cli, 'check' ) );
	}

	/**
	 * List all roles.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster role list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function role_list( $args, $assoc_args ) {
		$rows = array();

		foreach ( $this->roles->all() as $role ) {
			$rows[] = array(
				'role'    => $role['slug'],
				'name'    => $role['name'],
				'users'   => $role['users'],
				'caps'    => count( $role['caps'] ),
				'builtin' => $role['builtin'] ? 'yes' : 'no',
				'rule'    => $this->scopes->get( 'role:' . $role['slug'] ) ? 'yes' : 'no',
			);
		}

		Utils\format_items( Utils\get_flag_value( $assoc_args, 'format', 'table' ), $rows, array( 'role', 'name', 'users', 'caps', 'builtin', 'rule' ) );
	}

	/**
	 * Create a role.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Role slug, e.g. "page_keeper".
	 *
	 * <name>
	 * : Display name, e.g. "Page Keeper".
	 *
	 * [--clone=<role>]
	 * : Copy capabilities from this role. Without it the new role can only "read".
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster role create page_keeper "Page Keeper" --clone=author
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function role_create( $args, $assoc_args ) {
		$this->done(
			$this->roles->create( $args[0], $args[1], (string) Utils\get_flag_value( $assoc_args, 'clone', '' ) ),
			sprintf( 'Created role "%s".', $args[0] )
		);
	}

	/**
	 * Change a role's display name. The slug stays the same.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Role slug.
	 *
	 * <name>
	 * : New display name.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster role rename page_keeper "Page Editor"
	 *
	 * @param array $args Positional arguments.
	 */
	public function role_rename( $args ) {
		$this->done( $this->roles->rename( $args[0], $args[1] ), sprintf( 'Renamed role "%s" to "%s".', $args[0], $args[1] ) );
	}

	/**
	 * Put a built-in role back to the capabilities WordPress ships with.
	 *
	 * Only the named role changes. Other roles keep any changes you made.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : One of: administrator, editor, author, contributor, subscriber.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster role reset editor
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function role_reset( $args, $assoc_args ) {
		WP_CLI::confirm( sprintf( 'Reset the role "%s" to WordPress defaults?', $args[0] ), $assoc_args );

		$this->done( $this->roles->reset( $args[0] ), sprintf( 'Reset role "%s" to WordPress defaults.', $args[0] ) );
	}

	/**
	 * Show which roles hold risky capabilities, and how many users that affects.
	 *
	 * ## OPTIONS
	 *
	 * [--strict]
	 * : Exit with an error if any role other than administrator, with at least
	 * one user, holds a critical capability. Useful in deployment checks.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster audit
	 *     $ wp rolecoster audit --strict
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function audit( $args, $assoc_args ) {
		$rows     = array();
		$findings = array();

		foreach ( $this->roles->all() as $role ) {
			$risky = $this->capabilities->risky( $role['caps'] );

			$rows[] = array(
				'role'     => $role['slug'],
				'users'    => $role['users'],
				'critical' => $risky['critical'] ? implode( ', ', $risky['critical'] ) : '-',
				'high'     => count( $risky['high'] ),
			);

			if ( 'administrator' !== $role['slug'] && $risky['critical'] && $role['users'] > 0 ) {
				$findings[] = sprintf( '%s (%d user(s)) holds: %s', $role['slug'], $role['users'], implode( ', ', $risky['critical'] ) );
			}
		}

		Utils\format_items( Utils\get_flag_value( $assoc_args, 'format', 'table' ), $rows, array( 'role', 'users', 'critical', 'high' ) );

		if ( 'table' !== Utils\get_flag_value( $assoc_args, 'format', 'table' ) && ! Utils\get_flag_value( $assoc_args, 'strict', false ) ) {
			return;
		}

		foreach ( $findings as $finding ) {
			WP_CLI::warning( 'Critical capability outside administrator: ' . $finding );
		}

		if ( $findings && Utils\get_flag_value( $assoc_args, 'strict', false ) ) {
			WP_CLI::halt( 1 );
		}

		if ( ! $findings ) {
			WP_CLI::success( 'No critical capabilities outside the administrator role.' );
		}
	}

	/**
	 * Export all roles and access rules as JSON.
	 *
	 * ## OPTIONS
	 *
	 * [--file=<path>]
	 * : Write to this file instead of printing to the screen.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster export --file=roles.json
	 *     $ wp rolecoster export > roles.json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function export( $args, $assoc_args ) {
		$json = (string) wp_json_encode( $this->portability->export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		$file = (string) Utils\get_flag_value( $assoc_args, 'file', '' );

		if ( '' === $file ) {
			WP_CLI::line( $json );
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- command-line export to a path the operator chose.
		if ( false === file_put_contents( $file, $json . "\n" ) ) {
			WP_CLI::error( sprintf( 'Could not write to %s.', $file ) );
		}

		WP_CLI::success( sprintf( 'Exported to %s.', $file ) );
	}

	/**
	 * Apply an export file to this site.
	 *
	 * Roles in the file are created or updated to match. Nothing is deleted.
	 * Rules find their pages by address, so the file works across sites.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to a Role-Coster export file. Use "-" to read from standard input.
	 *
	 * [--dry-run]
	 * : Show what would change without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster import roles.json --dry-run
	 *     $ wp rolecoster import roles.json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function import( $args, $assoc_args ) {
		$source = '-' === $args[0] ? 'php://stdin' : $args[0];

		if ( '-' !== $args[0] && ! is_readable( $source ) ) {
			WP_CLI::error( sprintf( 'Cannot read %s.', $source ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file or standard input.
		$data   = json_decode( (string) file_get_contents( $source ), true );
		$dry    = (bool) Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$report = $this->portability->import( $data, $dry );

		if ( is_wp_error( $report ) ) {
			WP_CLI::error( $report->get_error_message() );
		}

		foreach ( array( 'created' => 'Role created', 'updated' => 'Role updated', 'rules' => 'Rule saved' ) as $key => $label ) {
			foreach ( $report[ $key ] as $item ) {
				WP_CLI::line( sprintf( '%s%s: %s', $dry ? '[preview] ' : '', $label, $item ) );
			}
		}

		foreach ( $report['warnings'] as $warning ) {
			WP_CLI::warning( $warning );
		}

		WP_CLI::success(
			sprintf(
				$dry ? 'Preview only, nothing changed. Would create %d role(s), update %d role(s), save %d rule(s).' : 'Created %d role(s), updated %d role(s), saved %d rule(s).',
				count( $report['created'] ),
				count( $report['updated'] ),
				count( $report['rules'] )
			)
		);
	}

	/**
	 * Search all capabilities on the site, with a short explanation of each.
	 *
	 * The search looks at names and at everything written about a capability,
	 * so "password" finds edit_users.
	 *
	 * ## OPTIONS
	 *
	 * [<text>...]
	 * : Words to look for. Leave out to list every capability.
	 *
	 * [--risk=<risk>]
	 * : Show only one risk level.
	 * ---
	 * options:
	 *   - low
	 *   - medium
	 *   - high
	 *   - critical
	 *   - unknown
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster cap search publish
	 *     $ wp rolecoster cap search --risk=critical
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function cap_search( $args, $assoc_args ) {
		$terms   = array_map( 'strtolower', $args );
		$risk    = Utils\get_flag_value( $assoc_args, 'risk', '' );
		$holders = $this->holders();
		$names   = array_unique( array_merge( $this->roles->known_caps(), $this->capabilities->documented() ) );
		$rows    = array();

		sort( $names );

		foreach ( $names as $cap ) {
			$entry = $this->capabilities->describe( $cap );
			$roles = isset( $holders[ $cap ] ) ? $holders[ $cap ] : array();
			$text  = strtolower( implode( ' ', array_merge( array( $cap, str_replace( '_', ' ', $cap ), $entry['title'], $entry['what'], $entry['caution'] ), $entry['can'], $roles ) ) );

			if ( '' !== $risk && $entry['risk'] !== $risk ) {
				continue;
			}

			foreach ( $terms as $term ) {
				if ( false === strpos( $text, $term ) ) {
					continue 2;
				}
			}

			$rows[] = array(
				'capability' => $cap,
				'meaning'    => $entry['title'],
				'risk'       => $entry['risk'],
				'roles'      => $roles ? implode( ', ', $roles ) : '-',
			);
		}

		if ( ! $rows && 'table' === Utils\get_flag_value( $assoc_args, 'format', 'table' ) ) {
			WP_CLI::line( 'No capabilities match.' );
			return;
		}

		Utils\format_items( Utils\get_flag_value( $assoc_args, 'format', 'table' ), $rows, array( 'capability', 'meaning', 'risk', 'roles' ) );
	}

	/**
	 * Explain one capability: what it does, how risky it is, who has it.
	 *
	 * ## OPTIONS
	 *
	 * <cap>
	 * : Capability name.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster cap explain edit_others_posts
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function cap_explain( $args, $assoc_args ) {
		$cap     = sanitize_key( $args[0] );
		$entry   = $this->capabilities->describe( $cap );
		$risks   = $this->capabilities->risks();
		$holders = $this->holders();

		$entry['capability'] = $cap;
		$entry['roles']      = isset( $holders[ $cap ] ) ? $holders[ $cap ] : array();

		if ( 'json' === Utils\get_flag_value( $assoc_args, 'format', 'text' ) ) {
			WP_CLI::line( (string) wp_json_encode( $entry ) );
			return;
		}

		WP_CLI::line( WP_CLI::colorize( '%B' . $cap . '%n  ' . $entry['title'] ) );
		WP_CLI::line( $risks[ $entry['risk'] ]['label'] . ': ' . $risks[ $entry['risk'] ]['text'] );
		WP_CLI::line( '' );
		WP_CLI::line( wordwrap( $entry['what'], 78 ) );
		WP_CLI::line( '' );
		WP_CLI::line( 'With this, someone can:' );

		foreach ( $entry['can'] as $line ) {
			WP_CLI::line( '  - ' . $line );
		}

		WP_CLI::line( '' );
		WP_CLI::line( 'Keep in mind:' );
		WP_CLI::line( wordwrap( $entry['caution'], 78 ) );
		WP_CLI::line( '' );
		WP_CLI::line( 'Roles that have it now: ' . ( $entry['roles'] ? implode( ', ', $entry['roles'] ) : 'none' ) );

		if ( $entry['related'] ) {
			WP_CLI::line( 'Related: ' . implode( ', ', $entry['related'] ) );
		}
	}

	/**
	 * Which roles hold each capability.
	 *
	 * @return array<string, string[]> Capability name => role names.
	 */
	private function holders() {
		$holders = array();

		foreach ( $this->roles->all() as $role ) {
			foreach ( $role['caps'] as $cap ) {
				$holders[ $cap ][] = $role['name'];
			}
		}

		return $holders;
	}

	/**
	 * Delete a role and move its users to another role.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Role to delete.
	 *
	 * [--reassign=<role>]
	 * : Role its users move to. Defaults to the site's default role.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster role delete page_keeper --reassign=author
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function role_delete( $args, $assoc_args ) {
		WP_CLI::confirm( sprintf( 'Delete the role "%s"?', $args[0] ), $assoc_args );

		$this->done(
			$this->roles->delete( $args[0], (string) Utils\get_flag_value( $assoc_args, 'reassign', '' ) ),
			sprintf( 'Deleted role "%s".', $args[0] )
		);
	}

	/**
	 * List the capabilities of a role.
	 *
	 * ## OPTIONS
	 *
	 * <role>
	 * : Role slug.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: list
	 * options:
	 *   - list
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster cap list author
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function cap_list( $args, $assoc_args ) {
		$all = $this->roles->all();

		if ( ! isset( $all[ $args[0] ] ) ) {
			WP_CLI::error( sprintf( 'The role "%s" does not exist.', $args[0] ) );
		}

		if ( 'json' === Utils\get_flag_value( $assoc_args, 'format', 'list' ) ) {
			WP_CLI::line( (string) wp_json_encode( $all[ $args[0] ]['caps'] ) );
			return;
		}

		foreach ( $all[ $args[0] ]['caps'] as $cap ) {
			WP_CLI::line( $cap );
		}
	}

	/**
	 * Give a role one or more capabilities. Unknown names become custom capabilities.
	 *
	 * ## OPTIONS
	 *
	 * <role>
	 * : Role slug.
	 *
	 * <cap>...
	 * : One or more capability names.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster cap add author edit_pages manage_newsletter
	 *
	 * @param array $args Positional arguments.
	 */
	public function cap_add( $args ) {
		$role = array_shift( $args );

		$this->done( $this->roles->add_caps( $role, $args ), sprintf( 'Added %d capability(ies) to "%s".', count( $args ), $role ) );
	}

	/**
	 * Take one or more capabilities away from a role.
	 *
	 * ## OPTIONS
	 *
	 * <role>
	 * : Role slug.
	 *
	 * <cap>...
	 * : One or more capability names.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster cap remove author upload_files
	 *
	 * @param array $args Positional arguments.
	 */
	public function cap_remove( $args ) {
		$role = array_shift( $args );

		$this->done( $this->roles->remove_caps( $role, $args ), sprintf( 'Removed %d capability(ies) from "%s".', count( $args ), $role ) );
	}

	/**
	 * List all content access rules.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster rule list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function rule_list( $args, $assoc_args ) {
		$rows = array();

		foreach ( $this->scopes->all() as $subject => $scope ) {
			$rows[] = $this->row( $subject, $scope );
		}

		if ( ! $rows && 'table' === Utils\get_flag_value( $assoc_args, 'format', 'table' ) ) {
			WP_CLI::line( 'No rules yet. Create one with: wp rolecoster rule set role:author --posts=<id> --lockdown' );
			return;
		}

		Utils\format_items( Utils\get_flag_value( $assoc_args, 'format', 'table' ), $rows, array( 'subject', 'posts', 'children', 'actions', 'lockdown', 'expires' ) );
	}

	/**
	 * Show the rule of one role or user.
	 *
	 * ## OPTIONS
	 *
	 * <subject>
	 * : "role:<slug>" or "user:<id|login|email>".
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: yaml
	 * options:
	 *   - yaml
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster rule get user:jane
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function rule_get( $args, $assoc_args ) {
		$subject = $this->subject( $args[0] );
		$scope   = $this->scopes->get( $subject );

		if ( ! $scope ) {
			WP_CLI::error( sprintf( 'There is no rule for %s.', $subject ) );
		}

		// Show the expiry as a date in the site's timezone rather than a raw timestamp.
		$scope['expired'] = $this->scopes->is_expired( $scope );
		$scope['expires'] = $scope['expires'] ? $this->scopes->expiry_text( $scope ) : 'never';

		WP_CLI::print_value( $scope, array( 'format' => Utils\get_flag_value( $assoc_args, 'format', 'yaml' ) ) );
	}

	/**
	 * Create or replace the rule of a role or user.
	 *
	 * ## OPTIONS
	 *
	 * <subject>
	 * : "role:<slug>" or "user:<id|login|email>".
	 *
	 * [--posts=<ids>]
	 * : Comma-separated IDs of the posts or pages the subject may work on.
	 *
	 * [--actions=<actions>]
	 * : Comma-separated list of what they may do there: edit, publish, delete.
	 * ---
	 * default: edit
	 * ---
	 *
	 * [--children]
	 * : Also cover child pages of the listed pages.
	 *
	 * [--lockdown]
	 * : Deny all other content. The subject can work on the listed posts and nothing else.
	 *
	 * [--expires=<datetime>]
	 * : When access to the listed posts ends, in the site's timezone. Accepts
	 * "2027-01-31 18:00" as well as relative forms like "+2 weeks". A lockdown
	 * stays in force after this date; delete the rule to lift it.
	 *
	 * ## EXAMPLES
	 *
	 *     # Authors may edit and publish page 42, and nothing else.
	 *     $ wp rolecoster rule set role:author --posts=42 --actions=edit,publish --lockdown
	 *
	 *     # Jane keeps her normal role but may also edit pages 7 and 9.
	 *     $ wp rolecoster rule set user:jane --posts=7,9
	 *
	 *     # A freelancer may edit page 42 for the next two weeks.
	 *     $ wp rolecoster rule set user:sam --posts=42 --lockdown --expires="+2 weeks"
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function rule_set( $args, $assoc_args ) {
		$subject = $this->subject( $args[0] );

		$result = $this->scopes->set(
			$subject,
			array(
				'post_ids' => (string) Utils\get_flag_value( $assoc_args, 'posts', '' ),
				'actions'  => explode( ',', (string) Utils\get_flag_value( $assoc_args, 'actions', 'edit' ) ),
				'children' => (bool) Utils\get_flag_value( $assoc_args, 'children', false ),
				'lockdown' => (bool) Utils\get_flag_value( $assoc_args, 'lockdown', false ),
				'expires'  => (string) Utils\get_flag_value( $assoc_args, 'expires', '' ),
			)
		);

		$this->done( $result, sprintf( 'Saved rule for %s.', $subject ) );
	}

	/**
	 * Set or clear the expiry date of an existing rule.
	 *
	 * ## OPTIONS
	 *
	 * <subject>
	 * : "role:<slug>" or "user:<id|login|email>".
	 *
	 * <datetime>
	 * : When access ends, in the site's timezone, e.g. "2027-01-31 18:00" or
	 * "+3 days". Use "never" to remove the expiry.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster rule expire user:sam "friday 18:00"
	 *     $ wp rolecoster rule expire user:sam never
	 *
	 * @param array $args Positional arguments.
	 */
	public function rule_expire( $args ) {
		$subject = $this->subject( $args[0] );
		$scope   = $this->scopes->get( $subject );

		if ( ! $scope ) {
			WP_CLI::error( sprintf( 'There is no rule for %s.', $subject ) );
		}

		$scope['expires'] = (string) $args[1];
		$result           = $this->scopes->set( $subject, $scope );
		$saved            = $this->scopes->get( $subject );

		$this->done(
			$result,
			$saved && $saved['expires']
				? sprintf( 'Access for %s ends on %s (%s).', $subject, $this->scopes->expiry_text( $saved ), wp_timezone_string() )
				: sprintf( 'The rule for %s no longer expires.', $subject )
		);
	}

	/**
	 * Add posts to an existing rule (or start a new one).
	 *
	 * ## OPTIONS
	 *
	 * <subject>
	 * : "role:<slug>" or "user:<id|login|email>".
	 *
	 * <post-id>...
	 * : One or more post or page IDs.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster rule allow role:author 42 57
	 *
	 * @param array $args Positional arguments.
	 */
	public function rule_allow( $args ) {
		$subject = $this->subject( array_shift( $args ) );
		$scope   = $this->scopes->get( $subject );
		$scope   = $scope ? $scope : array( 'post_ids' => array() );

		$scope['post_ids'] = array_merge( $scope['post_ids'], $args );

		$this->done( $this->scopes->set( $subject, $scope ), sprintf( 'Updated rule for %s.', $subject ) );
	}

	/**
	 * Remove posts from a rule.
	 *
	 * ## OPTIONS
	 *
	 * <subject>
	 * : "role:<slug>" or "user:<id|login|email>".
	 *
	 * <post-id>...
	 * : One or more post or page IDs.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster rule revoke role:author 57
	 *
	 * @param array $args Positional arguments.
	 */
	public function rule_revoke( $args ) {
		$subject = $this->subject( array_shift( $args ) );
		$scope   = $this->scopes->get( $subject );

		if ( ! $scope ) {
			WP_CLI::error( sprintf( 'There is no rule for %s.', $subject ) );
		}

		$scope['post_ids'] = array_diff( $scope['post_ids'], array_map( 'intval', $args ) );

		$this->done( $this->scopes->set( $subject, $scope ), sprintf( 'Updated rule for %s.', $subject ) );
	}

	/**
	 * Delete the rule of a role or user.
	 *
	 * ## OPTIONS
	 *
	 * <subject>
	 * : "role:<slug>" or "user:<id|login|email>".
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster rule delete role:author
	 *
	 * @param array $args Positional arguments.
	 */
	public function rule_delete( $args ) {
		$subject = $this->subject( $args[0] );

		if ( ! $this->scopes->delete( $subject ) ) {
			WP_CLI::error( sprintf( 'There is no rule for %s.', $subject ) );
		}

		WP_CLI::success( sprintf( 'Deleted rule for %s.', $subject ) );
	}

	/**
	 * Check whether a user may do something to a post, and explain why.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID, login or email.
	 *
	 * <action>
	 * : What to check.
	 * ---
	 * options:
	 *   - edit
	 *   - publish
	 *   - delete
	 * ---
	 *
	 * <post-id>
	 * : Post or page ID.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp rolecoster check jane edit 42
	 *     Allowed: jane can edit "Opening hours" (page #42).
	 *
	 * @param array $args Positional arguments.
	 */
	public function check( $args ) {
		$user = $this->user( $args[0] );
		$post = get_post( (int) $args[2] );

		if ( ! $post ) {
			WP_CLI::error( sprintf( 'There is no post or page with ID %d.', (int) $args[2] ) );
		}

		$verdict = $this->enforcer->explain( $user->ID, $post->ID, $args[1] );

		WP_CLI::line(
			sprintf(
				'%s: %s %s %s "%s" (%s #%d).',
				$verdict['allowed'] ? 'Allowed' : 'Denied',
				$user->user_login,
				$verdict['allowed'] ? 'can' : 'cannot',
				$args[1],
				$post->post_title,
				$post->post_type,
				$post->ID
			)
		);
		WP_CLI::line( 'Why: ' . $verdict['reason'] );

		if ( ! $verdict['allowed'] ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * Turn CLI input into a canonical subject key, or stop with an error.
	 *
	 * Accepts a login or email after "user:", which the dashboard never needs.
	 *
	 * @param string $raw Raw subject from the command line.
	 * @return string
	 */
	private function subject( $raw ) {
		if ( 0 === strpos( $raw, 'user:' ) ) {
			$raw = 'user:' . $this->user( substr( $raw, 5 ) )->ID;
		}

		$parsed = $this->scopes->parse_subject( $raw );

		if ( is_wp_error( $parsed ) ) {
			WP_CLI::error( $parsed->get_error_message() );
		}

		return $parsed['key'];
	}

	/**
	 * Find a user by ID, login or email, or stop with an error.
	 *
	 * @param string $ref User reference.
	 * @return \WP_User
	 */
	private function user( $ref ) {
		$user = is_numeric( $ref ) ? get_user_by( 'id', (int) $ref ) : get_user_by( 'login', $ref );
		$user = $user ? $user : get_user_by( 'email', $ref );

		if ( ! $user ) {
			WP_CLI::error( sprintf( 'No user found for "%s".', $ref ) );
		}

		return $user;
	}

	/**
	 * Flatten a scope into a table row.
	 *
	 * @param string $subject Subject key.
	 * @param array  $scope   Scope.
	 * @return array<string, string>
	 */
	private function row( $subject, array $scope ) {
		return array(
			'subject'  => $subject,
			'posts'    => implode( ',', $scope['post_ids'] ),
			'children' => $scope['children'] ? 'yes' : 'no',
			'actions'  => implode( ',', $scope['actions'] ),
			'lockdown' => $scope['lockdown'] ? 'yes' : 'no',
			'expires'  => $scope['expires'] ? $this->scopes->expiry_text( $scope ) . ( $this->scopes->is_expired( $scope ) ? ' (expired)' : '' ) : 'never',
		);
	}

	/**
	 * Print success, or stop with the error's message.
	 *
	 * @param true|\WP_Error $result  Result of a service call.
	 * @param string         $message Success message.
	 */
	private function done( $result, $message ) {
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success( $message );
	}
}
