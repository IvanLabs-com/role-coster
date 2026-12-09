<?php
/**
 * Plain-language reference for WordPress capabilities.
 *
 * @package RoleCoster
 */

namespace RoleCoster;

defined( 'ABSPATH' ) || exit;

/**
 * Explains what each capability unlocks, how risky it is, and what it is
 * usually combined with. Powers the help sidebar on the role screen.
 *
 * Every entry has the same shape:
 *
 *     array(
 *         'title'   => string,   // The capability as a short phrase.
 *         'group'   => string,   // Key from groups().
 *         'risk'    => string,   // low | medium | high | critical | unknown.
 *         'what'    => string,   // One or two sentences: what it is.
 *         'can'     => string[], // Concrete things a person can then do.
 *         'caution' => string,   // What to keep in mind before granting it.
 *         'related' => string[], // Capability names worth looking at next.
 *     )
 */
class Capabilities {

	/**
	 * Capability name => array( slot, post type object ), built on first use.
	 *
	 * @var array<string, array{0: string, 1: \WP_Post_Type}>|null
	 */
	private $type_caps = null;

	/**
	 * Groups, in display order.
	 *
	 * @return array<string, string>
	 */
	public function groups() {
		return array(
			'posts'      => __( 'Posts', 'role-coster' ),
			'pages'      => __( 'Pages', 'role-coster' ),
			'content'    => __( 'Other content types', 'role-coster' ),
			'media'      => __( 'Media and comments', 'role-coster' ),
			'users'      => __( 'Users', 'role-coster' ),
			'appearance' => __( 'Appearance', 'role-coster' ),
			'plugins'    => __( 'Plugins', 'role-coster' ),
			'site'       => __( 'Site', 'role-coster' ),
			'custom'     => __( 'Custom and other', 'role-coster' ),
			'legacy'     => __( 'Legacy user levels', 'role-coster' ),
		);
	}

	/**
	 * Risk levels with a label and a one-line meaning.
	 *
	 * @return array<string, array{label: string, text: string}>
	 */
	public function risks() {
		return array(
			'low'      => array(
				'label' => __( 'Low risk', 'role-coster' ),
				'text'  => __( 'Routine. Affects only the person\'s own work.', 'role-coster' ),
			),
			'medium'   => array(
				'label' => __( 'Medium risk', 'role-coster' ),
				'text'  => __( 'Affects other people\'s content, or what visitors see.', 'role-coster' ),
			),
			'high'     => array(
				'label' => __( 'High risk', 'role-coster' ),
				'text'  => __( 'Can change how the site looks or works, or expose private data.', 'role-coster' ),
			),
			'critical' => array(
				'label' => __( 'Critical', 'role-coster' ),
				'text'  => __( 'Can take over or break the site. Only for people you trust completely.', 'role-coster' ),
			),
			'unknown'  => array(
				'label' => __( 'Depends on what uses it', 'role-coster' ),
				'text'  => __( 'Not part of WordPress itself, so the risk depends on the plugin or theme that checks for it.', 'role-coster' ),
			),
		);
	}

	/**
	 * The group a capability belongs to.
	 *
	 * @param string $cap Capability name.
	 * @return string Key from groups().
	 */
	public function group_of( $cap ) {
		if ( 0 === strpos( $cap, 'level_' ) ) {
			return 'legacy';
		}

		$fixed = $this->fixed();

		if ( isset( $fixed[ $cap ] ) ) {
			return $fixed[ $cap ]['group'];
		}

		$types = $this->type_caps();

		if ( isset( $types[ $cap ] ) ) {
			$name = $types[ $cap ][1]->name;

			if ( 'post' === $name ) {
				return 'posts';
			}

			return 'page' === $name ? 'pages' : 'content';
		}

		return 'custom';
	}

	/**
	 * Explain one capability.
	 *
	 * @param string $cap Capability name.
	 * @return array See the class description for the shape.
	 */
	public function describe( $cap ) {
		$fixed = $this->fixed();

		if ( isset( $fixed[ $cap ] ) ) {
			return $fixed[ $cap ];
		}

		if ( 0 === strpos( $cap, 'level_' ) ) {
			return $this->legacy_level( $cap );
		}

		$types = $this->type_caps();

		if ( isset( $types[ $cap ] ) ) {
			return $this->post_type_cap( $types[ $cap ][0], $types[ $cap ][1] );
		}

		return array(
			'title'   => __( 'Custom capability', 'role-coster' ),
			'group'   => 'custom',
			'risk'    => 'unknown',
			'what'    => __( 'This capability is not part of WordPress itself. It was added by a plugin, a theme, or by you on this screen. On its own it does nothing: it only matters in the places where some code asks whether the current user has it.', 'role-coster' ),
			'can'     => array(
				__( 'Use whatever feature the plugin or theme protects with this name', 'role-coster' ),
				__( 'Nothing at all, if no active plugin or theme checks for it', 'role-coster' ),
			),
			'caution' => __( 'Check the documentation of the plugin that introduced it before handing it out. If you created it yourself, it works once your theme or plugin calls current_user_can() with this exact name.', 'role-coster' ),
			'related' => array(),
		);
	}

	/**
	 * Count a set of capabilities by risk level.
	 *
	 * @param string[] $caps Capability names.
	 * @return array{critical: string[], high: string[]} The risky ones, by level.
	 */
	public function risky( array $caps ) {
		$out = array(
			'critical' => array(),
			'high'     => array(),
		);

		foreach ( $caps as $cap ) {
			$risk = $this->describe( $cap )['risk'];

			if ( isset( $out[ $risk ] ) ) {
				$out[ $risk ][] = $cap;
			}
		}

		return $out;
	}

	/**
	 * Put capabilities in reading order: content capabilities follow the
	 * natural workflow (work on, edit, publish, delete, read private) instead
	 * of the alphabet; everything else is alphabetical.
	 *
	 * @param string[] $caps Capability names.
	 * @return string[]
	 */
	public function sort( array $caps ) {
		$workflow = array( 'edit_posts', 'create_posts', 'edit_published_posts', 'edit_others_posts', 'edit_private_posts', 'publish_posts', 'delete_posts', 'delete_published_posts', 'delete_others_posts', 'delete_private_posts', 'read_private_posts' );
		$types    = $this->type_caps();
		$keys     = array();

		foreach ( $caps as $cap ) {
			$position = isset( $types[ $cap ] ) ? (int) array_search( $types[ $cap ][0], $workflow, true ) : 99;
			// Natural order keeps level_2 before level_10.
			$keys[ $cap ] = sprintf( '%02d %s', $position, preg_replace_callback( '/\d+/', static function ( $m ) { return sprintf( '%04d', $m[0] ); }, $cap ) );
		}

		asort( $keys );

		return array_keys( $keys );
	}

	/**
	 * Every capability this reference documents by name: WordPress's own, plus
	 * those of each registered content type. Used to list capabilities that no
	 * role currently holds.
	 *
	 * @return string[]
	 */
	public function documented() {
		return array_merge( array_keys( $this->fixed() ), array_keys( $this->type_caps() ) );
	}

	/**
	 * Explain many capabilities at once.
	 *
	 * @param string[] $caps Capability names.
	 * @return array<string, array>
	 */
	public function describe_all( array $caps ) {
		$out = array();

		foreach ( $caps as $cap ) {
			$out[ $cap ] = $this->describe( $cap );
		}

		return $out;
	}

	/**
	 * Map every capability used by a registered post type to its slot and type.
	 *
	 * Built-in types are read first, so a capability shared with a custom type
	 * (many use the same names as Posts) is explained as the built-in one.
	 *
	 * @return array<string, array{0: string, 1: \WP_Post_Type}>
	 */
	private function type_caps() {
		if ( null !== $this->type_caps ) {
			return $this->type_caps;
		}

		$this->type_caps = array();

		$slots = array( 'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts', 'publish_posts', 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts', 'read_private_posts', 'create_posts' );
		$types = array_merge(
			array_filter( array( get_post_type_object( 'post' ), get_post_type_object( 'page' ) ) ),
			array_values(
				get_post_types(
					array(
						'show_ui'  => true,
						'_builtin' => false,
					),
					'objects'
				)
			)
		);

		foreach ( $types as $type ) {
			foreach ( $slots as $slot ) {
				if ( isset( $type->cap->$slot ) && ! isset( $this->type_caps[ $type->cap->$slot ] ) ) {
					$this->type_caps[ $type->cap->$slot ] = array( $slot, $type );
				}
			}
		}

		return $this->type_caps;
	}

	/**
	 * Explain a post type capability, worded for that type.
	 *
	 * @param string        $slot One of the WP_Post_Type capability slots.
	 * @param \WP_Post_Type $type Post type the capability belongs to.
	 * @return array
	 */
	private function post_type_cap( $slot, $type ) {
		$things = function_exists( 'mb_strtolower' ) ? mb_strtolower( $type->labels->name ) : strtolower( $type->labels->name );
		$cap    = $type->cap;
		$group  = 'post' === $type->name ? 'posts' : ( 'page' === $type->name ? 'pages' : 'content' );

		switch ( $slot ) {
			case 'edit_posts':
				$entry = array(
					/* translators: %s: plural content type name, e.g. "posts". */
					'title'   => sprintf( __( 'Work on %s', 'role-coster' ), $things ),
					'risk'    => 'low',
					/* translators: %s: plural content type name, e.g. "posts". */
					'what'    => sprintf( __( 'The starting point for working with %1$s. It opens the %1$s screen in the dashboard and lets someone write drafts and edit their own unpublished %1$s.', 'role-coster' ), $things ),
					'can'     => array(
						/* translators: %s: plural content type name. */
						sprintf( __( 'See the %s menu and list', 'role-coster' ), $things ),
						__( 'Create new drafts and submit them for review', 'role-coster' ),
						/* translators: %s: plural content type name. */
						sprintf( __( 'Edit their own %s that are not published yet', 'role-coster' ), $things ),
					),
					'caution' => 'post' === $type->name
						? __( 'On its own this does not allow publishing or changing anything that is already live. WordPress also uses this capability as a general "works on content" check, so removing it hides unrelated screens such as Comments and can break parts of the editor.', 'role-coster' )
						: __( 'On its own this does not allow publishing or changing anything that is already live. It is the first capability to give, and the last to take away.', 'role-coster' ),
					'related' => array( $cap->publish_posts, $cap->edit_published_posts, $cap->delete_posts ),
				);
				break;

			case 'edit_others_posts':
				$entry = array(
					/* translators: %s: plural content type name. */
					'title'   => sprintf( __( 'Edit other people\'s %s', 'role-coster' ), $things ),
					'risk'    => 'medium',
					/* translators: %s: plural content type name. */
					'what'    => sprintf( __( 'Lets someone edit %s written by anyone, not only their own.', 'role-coster' ), $things ),
					'can'     => array(
						/* translators: %s: plural content type name. */
						sprintf( __( 'Open and change %s that belong to other users', 'role-coster' ), $things ),
						__( 'Change who is listed as the author', 'role-coster' ),
						/* translators: %s: plural content type name. */
						sprintf( __( 'Edit comments left on those %s', 'role-coster' ), $things ),
					),
					'caution' => __( 'This is the main difference between an Author and an Editor. Whether it reaches live content depends on the "edit published" capability, so look at the two together.', 'role-coster' ),
					'related' => array( $cap->edit_published_posts, $cap->delete_others_posts, $cap->edit_posts ),
				);
				break;

			case 'edit_published_posts':
				$entry = array(
					/* translators: %s: plural content type name. */
					'title'   => sprintf( __( 'Edit published %s', 'role-coster' ), $things ),
					'risk'    => 'medium',
					/* translators: %s: plural content type name. */
					'what'    => sprintf( __( 'Lets someone change %s after they have gone live.', 'role-coster' ), $things ),
					'can'     => array(
						/* translators: %s: plural content type name. */
						sprintf( __( 'Update the text, images and settings of live %s', 'role-coster' ), $things ),
						__( 'Have those changes appear on the site the moment they save', 'role-coster' ),
						__( 'Switch a live item back to draft, taking it offline', 'role-coster' ),
					),
					'caution' => __( 'Without it, a person can write and submit, but loses the ability to touch an item once it is published. That is exactly how the Contributor role works.', 'role-coster' ),
					'related' => array( $cap->publish_posts, $cap->edit_others_posts, $cap->delete_published_posts ),
				);
				break;

			case 'edit_private_posts':
				$entry = array(
					/* translators: %s: plural content type name. */
					'title'   => sprintf( __( 'Edit private %s', 'role-coster' ), $things ),
					'risk'    => 'medium',
					/* translators: %s: plural content type name. */
					'what'    => sprintf( __( 'Private %1$s are hidden from visitors and from most logged-in users. This lets someone edit them.', 'role-coster' ), $things ),
					'can'     => array(
						/* translators: %s: plural content type name. */
						sprintf( __( 'Change %s that are marked Private', 'role-coster' ), $things ),
						__( 'Work on internal notes or members-only material', 'role-coster' ),
					),
					'caution' => __( 'Normally given together with "read private": being able to edit something you cannot see makes little sense.', 'role-coster' ),
					'related' => array( $cap->read_private_posts, $cap->delete_private_posts ),
				);
				break;

			case 'publish_posts':
				$entry = array(
					/* translators: %s: plural content type name. */
					'title'   => sprintf( __( 'Publish %s', 'role-coster' ), $things ),
					'risk'    => 'medium',
					/* translators: %s: plural content type name. */
					'what'    => sprintf( __( 'Lets someone make %s public, or schedule them, without anyone else approving first.', 'role-coster' ), $things ),
					'can'     => array(
						__( 'Press Publish instead of Submit for Review', 'role-coster' ),
						__( 'Schedule an item to go live at a future date', 'role-coster' ),
						__( 'Mark an item as Private', 'role-coster' ),
					),
					'caution' => __( 'This is your editorial gate. Leave it off for anyone whose work should be reviewed before visitors see it.', 'role-coster' ),
					'related' => array( $cap->edit_published_posts, $cap->edit_posts ),
				);
				break;

			case 'delete_posts':
				$entry = array(
					/* translators: %s: plural content type name. */
					'title'   => sprintf( __( 'Delete own unpublished %s', 'role-coster' ), $things ),
					'risk'    => 'low',
					/* translators: %s: plural content type name. */
					'what'    => sprintf( __( 'Lets someone bin their own %s as long as these are not published.', 'role-coster' ), $things ),
					'can'     => array(
						__( 'Move their own drafts to the Trash', 'role-coster' ),
						__( 'Empty those items from the Trash for good', 'role-coster' ),
					),
					'caution' => __( 'Covers only the person\'s own, not-yet-published items. Deleting live or other people\'s content needs the capabilities listed below.', 'role-coster' ),
					'related' => array( $cap->delete_published_posts, $cap->delete_others_posts ),
				);
				break;

			case 'delete_others_posts':
				$entry = array(
					/* translators: %s: plural content type name. */
					'title'   => sprintf( __( 'Delete other people\'s %s', 'role-coster' ), $things ),
					'risk'    => 'medium',
					/* translators: %s: plural content type name. */
					'what'    => sprintf( __( 'Lets someone delete %s that belong to other users.', 'role-coster' ), $things ),
					'can'     => array(
						/* translators: %s: plural content type name. */
						sprintf( __( 'Trash %s written by anyone on the site', 'role-coster' ), $things ),
						__( 'Permanently remove them from the Trash', 'role-coster' ),
					),
					'caution' => __( 'Trashed items can be restored for 30 days by default. Once the Trash is emptied they are gone unless you have a backup.', 'role-coster' ),
					'related' => array( $cap->delete_published_posts, $cap->edit_others_posts ),
				);
				break;

			case 'delete_published_posts':
				$entry = array(
					/* translators: %s: plural content type name. */
					'title'   => sprintf( __( 'Delete published %s', 'role-coster' ), $things ),
					'risk'    => 'medium',
					/* translators: %s: plural content type name. */
					'what'    => sprintf( __( 'Lets someone delete %s that are live on the site.', 'role-coster' ), $things ),
					'can'     => array(
						__( 'Remove live content from the site', 'role-coster' ),
						__( 'Do so without anyone else confirming', 'role-coster' ),
					),
					'caution' => __( 'Removing live content breaks every link pointing to it, including links from search engines and other websites.', 'role-coster' ),
					'related' => array( $cap->delete_posts, $cap->delete_others_posts, $cap->edit_published_posts ),
				);
				break;

			case 'delete_private_posts':
				$entry = array(
					/* translators: %s: plural content type name. */
					'title'   => sprintf( __( 'Delete private %s', 'role-coster' ), $things ),
					'risk'    => 'medium',
					/* translators: %s: plural content type name. */
					'what'    => sprintf( __( 'Lets someone delete %s that are marked Private.', 'role-coster' ), $things ),
					'can'     => array(
						/* translators: %s: plural content type name. */
						sprintf( __( 'Trash private %s', 'role-coster' ), $things ),
						__( 'Permanently remove them from the Trash', 'role-coster' ),
					),
					'caution' => __( 'Private content is often internal and not stored anywhere else, so a mistaken delete is easy to miss.', 'role-coster' ),
					'related' => array( $cap->read_private_posts, $cap->edit_private_posts ),
				);
				break;

			case 'read_private_posts':
				$entry = array(
					/* translators: %s: plural content type name. */
					'title'   => sprintf( __( 'Read private %s', 'role-coster' ), $things ),
					'risk'    => 'medium',
					/* translators: %s: plural content type name. */
					'what'    => sprintf( __( 'Lets someone see %s marked Private, on the site and in the dashboard.', 'role-coster' ), $things ),
					'can'     => array(
						/* translators: %s: plural content type name. */
						sprintf( __( 'View private %s when logged in', 'role-coster' ), $things ),
						__( 'See them in lists and search results in the dashboard', 'role-coster' ),
					),
					'caution' => __( 'Think about what is kept private on this site before granting it: this is a read-everything pass for that material.', 'role-coster' ),
					'related' => array( $cap->edit_private_posts, $cap->delete_private_posts ),
				);
				break;

			default:
				$entry = array(
					/* translators: %s: plural content type name. */
					'title'   => sprintf( __( 'Create %s', 'role-coster' ), $things ),
					'risk'    => 'low',
					/* translators: %s: plural content type name. */
					'what'    => sprintf( __( 'This content type separates creating from editing. This capability lets someone start new %s.', 'role-coster' ), $things ),
					'can'     => array(
						__( 'Use the Add New button', 'role-coster' ),
						__( 'Start new drafts', 'role-coster' ),
					),
					'caution' => __( 'Without it a person can still edit items they are allowed to, but cannot add new ones.', 'role-coster' ),
					'related' => array( $cap->edit_posts, $cap->publish_posts ),
				);
		}

		$entry['group']   = $group;
		$entry['related'] = array_values( array_unique( array_filter( $entry['related'] ) ) );

		return $entry;
	}

	/**
	 * Explain a numeric user level.
	 *
	 * @param string $cap Capability name, e.g. "level_7".
	 * @return array
	 */
	private function legacy_level( $cap ) {
		return array(
			/* translators: %s: level number. */
			'title'   => sprintf( __( 'User level %s', 'role-coster' ), substr( $cap, 6 ) ),
			'group'   => 'legacy',
			'risk'    => 'low',
			'what'    => __( 'A leftover from before 2005, when WordPress ranked users from 0 to 10 instead of using roles and capabilities. Levels are kept only so that very old plugins and themes keep working.', 'role-coster' ),
			'can'     => array(
				__( 'Pass checks in old code that still asks for a level', 'role-coster' ),
				__( 'Appear in author lists, which WordPress still builds from levels in a few places', 'role-coster' ),
			),
			'caution' => __( 'Do not use levels to grant or deny anything. Leave them as they are; changing them rarely helps and can make someone vanish from author dropdowns.', 'role-coster' ),
			'related' => array(),
		);
	}

	/**
	 * Hand-written entries for capabilities that are not tied to a post type.
	 *
	 * @return array<string, array>
	 */
	private function fixed() {
		static $entries = null;

		if ( null !== $entries ) {
			return $entries;
		}

		$entries = array(
			'read'               => array(
				'title'   => __( 'Use the dashboard', 'role-coster' ),
				'group'   => 'site',
				'risk'    => 'low',
				'what'    => __( 'The most basic capability. It lets a logged-in person reach the dashboard and manage their own profile.', 'role-coster' ),
				'can'     => array(
					__( 'Open the dashboard after logging in', 'role-coster' ),
					__( 'Edit their own name, email and password', 'role-coster' ),
					__( 'Read published content, like any visitor', 'role-coster' ),
				),
				'caution' => __( 'Almost every role should keep this. Without it a person can log in but lands on an error page.', 'role-coster' ),
				'related' => array( 'edit_posts' ),
			),
			'upload_files'       => array(
				'title'   => __( 'Upload files', 'role-coster' ),
				'group'   => 'media',
				'risk'    => 'low',
				'what'    => __( 'Gives access to the Media Library and lets someone add images, documents and other permitted file types.', 'role-coster' ),
				'can'     => array(
					__( 'Upload images, PDFs, audio and video', 'role-coster' ),
					__( 'Browse the Media Library and insert files into content', 'role-coster' ),
				),
				'caution' => __( 'Only safe file types are accepted. Uploads count against your storage, and everyone with this capability can see all files in the library, not just their own.', 'role-coster' ),
				'related' => array( 'unfiltered_upload', 'edit_posts' ),
			),
			'unfiltered_upload'  => array(
				'title'   => __( 'Upload any file type', 'role-coster' ),
				'group'   => 'media',
				'risk'    => 'critical',
				'what'    => __( 'Removes the safety list of permitted file types, so anything can be uploaded, including files that contain program code.', 'role-coster' ),
				'can'     => array(
					__( 'Upload file types WordPress normally refuses', 'role-coster' ),
					__( 'Place a script on the server that runs when visited', 'role-coster' ),
				),
				'caution' => __( 'It only takes effect if the site owner has deliberately switched on unfiltered uploads in wp-config.php, which is off by default. With that switch on, this is equivalent to full control of the server.', 'role-coster' ),
				'related' => array( 'upload_files' ),
			),
			'moderate_comments'  => array(
				'title'   => __( 'Moderate comments', 'role-coster' ),
				'group'   => 'media',
				'risk'    => 'medium',
				'what'    => __( 'Lets someone decide which comments appear on the site.', 'role-coster' ),
				'can'     => array(
					__( 'Approve comments or hold them back', 'role-coster' ),
					__( 'Mark comments as spam or move them to the Trash', 'role-coster' ),
					__( 'See comments that are awaiting moderation', 'role-coster' ),
				),
				'caution' => __( 'Changing the text of a comment also requires being allowed to edit the post it was left on. Pending comments show the commenter\'s email and IP address.', 'role-coster' ),
				'related' => array( 'edit_posts', 'edit_others_posts' ),
			),
			'manage_categories'  => array(
				'title'   => __( 'Manage categories and tags', 'role-coster' ),
				'group'   => 'media',
				'risk'    => 'medium',
				'what'    => __( 'Controls the site\'s categories and tags, and most custom taxonomies added by plugins.', 'role-coster' ),
				'can'     => array(
					__( 'Create, rename and delete categories and tags', 'role-coster' ),
					__( 'Change their web addresses (slugs)', 'role-coster' ),
				),
				'caution' => __( 'Deleting or renaming a category affects every post filed under it and changes archive addresses, which breaks existing links. Assigning existing categories to a post does not need this.', 'role-coster' ),
				'related' => array( 'edit_posts' ),
			),
			'manage_links'       => array(
				'title'   => __( 'Manage links (blogroll)', 'role-coster' ),
				'group'   => 'media',
				'risk'    => 'low',
				'what'    => __( 'Belongs to the Links Manager, an old feature for keeping a list of recommended sites.', 'role-coster' ),
				'can'     => array(
					__( 'Add, edit and delete blogroll links', 'role-coster' ),
				),
				'caution' => __( 'The Links Manager has been hidden since WordPress 3.5 unless a plugin switches it back on. On most sites this capability does nothing.', 'role-coster' ),
				'related' => array(),
			),
			'unfiltered_html'    => array(
				'title'   => __( 'Post unfiltered HTML', 'role-coster' ),
				'group'   => 'media',
				'risk'    => 'critical',
				'what'    => __( 'WordPress normally strips risky code out of what people write. This switches that filter off, so any HTML is saved exactly as typed, including scripts.', 'role-coster' ),
				'can'     => array(
					__( 'Embed scripts, iframes and forms in posts, pages and comments', 'role-coster' ),
					__( 'Paste in tracking codes and third-party widgets', 'role-coster' ),
				),
				'caution' => __( 'A script saved this way runs in the browser of whoever opens the page. If an administrator opens it, the script can act with that administrator\'s powers. Treat this as nearly equal to full control. It can be switched off for everyone with DISALLOW_UNFILTERED_HTML in wp-config.php.', 'role-coster' ),
				'related' => array( 'edit_posts', 'edit_published_posts' ),
			),
			'list_users'         => array(
				'title'   => __( 'See the list of users', 'role-coster' ),
				'group'   => 'users',
				'risk'    => 'medium',
				'what'    => __( 'Opens the Users screen.', 'role-coster' ),
				'can'     => array(
					__( 'See everyone who has an account, with their role', 'role-coster' ),
					__( 'See each person\'s email address', 'role-coster' ),
					__( 'Search and filter the user list', 'role-coster' ),
				),
				'caution' => __( 'Names and email addresses are personal data. Grant this only to people who need it, especially on sites with customers or members.', 'role-coster' ),
				'related' => array( 'edit_users', 'create_users' ),
			),
			'create_users'       => array(
				'title'   => __( 'Add new users', 'role-coster' ),
				'group'   => 'users',
				'risk'    => 'high',
				'what'    => __( 'Lets someone create accounts for other people.', 'role-coster' ),
				'can'     => array(
					__( 'Add a user and send them a login invitation', 'role-coster' ),
					__( 'Set the new user\'s name, email and password', 'role-coster' ),
				),
				'caution' => __( 'New accounts get the site\'s default role unless the person adding them can also change roles. Together with "change roles" this becomes the power to create administrators.', 'role-coster' ),
				'related' => array( 'promote_users', 'list_users', 'edit_users' ),
			),
			'edit_users'         => array(
				'title'   => __( 'Edit other users', 'role-coster' ),
				'group'   => 'users',
				'risk'    => 'critical',
				'what'    => __( 'Lets someone change the profile of any user on the site.', 'role-coster' ),
				'can'     => array(
					__( 'Change another person\'s email address', 'role-coster' ),
					__( 'Set a new password for them', 'role-coster' ),
					__( 'Log them out everywhere', 'role-coster' ),
				),
				'caution' => __( 'Whoever can reset an administrator\'s password can log in as that administrator. This capability is a route to full control of the site, even without any other.', 'role-coster' ),
				'related' => array( 'promote_users', 'list_users', 'delete_users' ),
			),
			'delete_users'       => array(
				'title'   => __( 'Delete users', 'role-coster' ),
				'group'   => 'users',
				'risk'    => 'high',
				'what'    => __( 'Lets someone remove user accounts.', 'role-coster' ),
				'can'     => array(
					__( 'Delete any account, including other administrators', 'role-coster' ),
					__( 'Choose to delete that person\'s content with them, or hand it to someone else', 'role-coster' ),
				),
				'caution' => __( 'A deleted account cannot be restored. If "delete all content" is chosen, that person\'s posts and pages go too.', 'role-coster' ),
				'related' => array( 'edit_users', 'remove_users' ),
			),
			'promote_users'      => array(
				'title'   => __( 'Change users\' roles', 'role-coster' ),
				'group'   => 'users',
				'risk'    => 'critical',
				'what'    => __( 'Lets someone decide which role another user has.', 'role-coster' ),
				'can'     => array(
					__( 'Raise any user to Administrator', 'role-coster' ),
					__( 'Lower or remove someone\'s role', 'role-coster' ),
					__( 'Choose the role when adding a new user', 'role-coster' ),
				),
				'caution' => __( 'Anyone holding this can make a second account an administrator and so take over the site. Give it only to people you would make administrators anyway.', 'role-coster' ),
				'related' => array( 'create_users', 'edit_users' ),
			),
			'remove_users'       => array(
				'title'   => __( 'Remove users from the site', 'role-coster' ),
				'group'   => 'users',
				'risk'    => 'medium',
				'what'    => __( 'On a network of sites (multisite), takes a user off this one site while keeping their account on the network.', 'role-coster' ),
				'can'     => array(
					__( 'Remove someone\'s access to this site', 'role-coster' ),
				),
				'caution' => __( 'On an ordinary single site this has almost no effect; deleting accounts is governed by "delete users".', 'role-coster' ),
				'related' => array( 'delete_users' ),
			),
			'switch_themes'      => array(
				'title'   => __( 'Switch themes', 'role-coster' ),
				'group'   => 'appearance',
				'risk'    => 'high',
				'what'    => __( 'Opens the Themes screen and lets someone activate a different installed theme.', 'role-coster' ),
				'can'     => array(
					__( 'Change the whole look of the site in one click', 'role-coster' ),
					__( 'Preview installed themes', 'role-coster' ),
				),
				'caution' => __( 'Switching themes takes effect for visitors immediately and can drop menus, widgets and layout settings that belonged to the old theme.', 'role-coster' ),
				'related' => array( 'edit_theme_options', 'install_themes' ),
			),
			'edit_theme_options' => array(
				'title'   => __( 'Customise the site\'s appearance', 'role-coster' ),
				'group'   => 'appearance',
				'risk'    => 'high',
				'what'    => __( 'Unlocks the design tools: the Site Editor and Customizer, menus, widgets, and site-wide styles.', 'role-coster' ),
				'can'     => array(
					__( 'Edit templates, headers and footers', 'role-coster' ),
					__( 'Change navigation menus and widgets', 'role-coster' ),
					__( 'Change colours, fonts and add custom CSS', 'role-coster' ),
				),
				'caution' => __( 'Everything here shows on every page of the site. A mistake in a template or menu is visible to all visitors straight away.', 'role-coster' ),
				'related' => array( 'switch_themes', 'manage_options' ),
			),
			'edit_themes'        => array(
				'title'   => __( 'Edit theme code', 'role-coster' ),
				'group'   => 'appearance',
				'risk'    => 'critical',
				'what'    => __( 'Opens the Theme File Editor, where the theme\'s program code can be changed directly in the browser.', 'role-coster' ),
				'can'     => array(
					__( 'Change PHP, CSS and JavaScript files of any installed theme', 'role-coster' ),
					__( 'Run any code on the server', 'role-coster' ),
				),
				'caution' => __( 'Being able to write code that the server runs is full control of the site and its database. One typing mistake can also take the site down. Many hosts disable this editor with DISALLOW_FILE_EDIT.', 'role-coster' ),
				'related' => array( 'edit_plugins', 'install_themes' ),
			),
			'install_themes'     => array(
				'title'   => __( 'Install themes', 'role-coster' ),
				'group'   => 'appearance',
				'risk'    => 'critical',
				'what'    => __( 'Lets someone add new themes, from the WordPress directory or by uploading a zip file.', 'role-coster' ),
				'can'     => array(
					__( 'Install any theme from WordPress.org', 'role-coster' ),
					__( 'Upload a theme file from their computer', 'role-coster' ),
				),
				'caution' => __( 'A theme is program code. Uploading one is a way to put any code on the server, so this is as powerful as editing code directly.', 'role-coster' ),
				'related' => array( 'switch_themes', 'update_themes', 'delete_themes' ),
			),
			'update_themes'      => array(
				'title'   => __( 'Update themes', 'role-coster' ),
				'group'   => 'appearance',
				'risk'    => 'high',
				'what'    => __( 'Lets someone install new versions of themes that are already on the site.', 'role-coster' ),
				'can'     => array(
					__( 'See which themes have updates waiting', 'role-coster' ),
					__( 'Run those updates', 'role-coster' ),
				),
				'caution' => __( 'Updates usually fix problems, but a new version can change the design or clash with customisations. Changes made directly in a theme\'s files are overwritten.', 'role-coster' ),
				'related' => array( 'install_themes', 'update_core', 'update_plugins' ),
			),
			'delete_themes'      => array(
				'title'   => __( 'Delete themes', 'role-coster' ),
				'group'   => 'appearance',
				'risk'    => 'high',
				'what'    => __( 'Lets someone remove installed themes that are not in use.', 'role-coster' ),
				'can'     => array(
					__( 'Delete inactive themes from the server', 'role-coster' ),
				),
				'caution' => __( 'Deleting a parent theme breaks any child theme built on it. Customisations stored in the theme\'s files are lost.', 'role-coster' ),
				'related' => array( 'install_themes', 'switch_themes' ),
			),
			'activate_plugins'   => array(
				'title'   => __( 'Activate and deactivate plugins', 'role-coster' ),
				'group'   => 'plugins',
				'risk'    => 'high',
				'what'    => __( 'Opens the Plugins screen and lets someone switch installed plugins on and off.', 'role-coster' ),
				'can'     => array(
					__( 'See every installed plugin', 'role-coster' ),
					__( 'Turn features of the site on or off', 'role-coster' ),
				),
				'caution' => __( 'Deactivating the wrong plugin can take away a shop, a form or a security layer in one click. That includes this plugin: with it off, access rules stop applying.', 'role-coster' ),
				'related' => array( 'install_plugins', 'update_plugins', 'delete_plugins' ),
			),
			'edit_plugins'       => array(
				'title'   => __( 'Edit plugin code', 'role-coster' ),
				'group'   => 'plugins',
				'risk'    => 'critical',
				'what'    => __( 'Opens the Plugin File Editor, where plugin program code can be changed directly in the browser.', 'role-coster' ),
				'can'     => array(
					__( 'Change the code of any installed plugin', 'role-coster' ),
					__( 'Run any code on the server', 'role-coster' ),
				),
				'caution' => __( 'Full control of the site and its database, plus the ability to break it with one typing mistake. Many hosts disable this editor with DISALLOW_FILE_EDIT.', 'role-coster' ),
				'related' => array( 'edit_themes', 'install_plugins' ),
			),
			'install_plugins'    => array(
				'title'   => __( 'Install plugins', 'role-coster' ),
				'group'   => 'plugins',
				'risk'    => 'critical',
				'what'    => __( 'Lets someone add new plugins, from the WordPress directory or by uploading a zip file.', 'role-coster' ),
				'can'     => array(
					__( 'Install any plugin from WordPress.org', 'role-coster' ),
					__( 'Upload a plugin file from their computer', 'role-coster' ),
				),
				'caution' => __( 'A plugin can do anything on the site. Whoever can install one can install one that hands them full control.', 'role-coster' ),
				'related' => array( 'activate_plugins', 'update_plugins', 'delete_plugins' ),
			),
			'update_plugins'     => array(
				'title'   => __( 'Update plugins', 'role-coster' ),
				'group'   => 'plugins',
				'risk'    => 'high',
				'what'    => __( 'Lets someone install new versions of plugins that are already on the site.', 'role-coster' ),
				'can'     => array(
					__( 'See which plugins have updates waiting', 'role-coster' ),
					__( 'Run those updates, and switch automatic updates on or off', 'role-coster' ),
				),
				'caution' => __( 'Keeping plugins updated is good practice, but an update can change behaviour or clash with another plugin. Have a backup before large updates.', 'role-coster' ),
				'related' => array( 'install_plugins', 'update_core', 'update_themes' ),
			),
			'delete_plugins'     => array(
				'title'   => __( 'Delete plugins', 'role-coster' ),
				'group'   => 'plugins',
				'risk'    => 'high',
				'what'    => __( 'Lets someone remove inactive plugins from the server.', 'role-coster' ),
				'can'     => array(
					__( 'Delete a plugin\'s files', 'role-coster' ),
					__( 'Trigger that plugin\'s clean-up, which often erases its settings and data', 'role-coster' ),
				),
				'caution' => __( 'Many plugins delete everything they stored when they are deleted. Reinstalling later does not bring that data back.', 'role-coster' ),
				'related' => array( 'activate_plugins', 'install_plugins' ),
			),
			'manage_options'     => array(
				'title'   => __( 'Manage site settings', 'role-coster' ),
				'group'   => 'site',
				'risk'    => 'critical',
				'what'    => __( 'The master key to the Settings menu. Most plugins also protect their own settings screens with it, this one included.', 'role-coster' ),
				'can'     => array(
					__( 'Change the site title, address, language and timezone', 'role-coster' ),
					__( 'Open or close registration and choose the role new users get', 'role-coster' ),
					__( 'Change permalinks, reading, discussion and privacy settings', 'role-coster' ),
					__( 'Reach the settings of most plugins', 'role-coster' ),
				),
				'caution' => __( 'Someone with this can open registration and set the default role to Administrator, or point the site at a different address. In practice it means "administrator".', 'role-coster' ),
				'related' => array( 'edit_theme_options', 'activate_plugins', 'promote_users' ),
			),
			'update_core'        => array(
				'title'   => __( 'Update WordPress', 'role-coster' ),
				'group'   => 'site',
				'risk'    => 'high',
				'what'    => __( 'Opens the Updates screen and lets someone install new versions of WordPress itself.', 'role-coster' ),
				'can'     => array(
					__( 'Update WordPress to a newer version', 'role-coster' ),
					__( 'Reinstall the current version', 'role-coster' ),
					__( 'Update translations', 'role-coster' ),
				),
				'caution' => __( 'Major updates occasionally clash with older themes or plugins. Take a backup first; going back to a previous version is not a one-click job.', 'role-coster' ),
				'related' => array( 'update_plugins', 'update_themes' ),
			),
			'import'             => array(
				'title'   => __( 'Import content', 'role-coster' ),
				'group'   => 'site',
				'risk'    => 'high',
				'what'    => __( 'Opens Tools > Import, for bringing in content from another site or system.', 'role-coster' ),
				'can'     => array(
					__( 'Add posts, pages, comments and media in bulk', 'role-coster' ),
					__( 'Create new authors as part of an import', 'role-coster' ),
				),
				'caution' => __( 'An import can add thousands of items at once and there is no undo. Imported content skips the usual editorial review.', 'role-coster' ),
				'related' => array( 'export', 'create_users' ),
			),
			'export'             => array(
				'title'   => __( 'Export content', 'role-coster' ),
				'group'   => 'site',
				'risk'    => 'high',
				'what'    => __( 'Opens Tools > Export, which downloads the site\'s content as a file.', 'role-coster' ),
				'can'     => array(
					__( 'Download all posts, pages and comments in one file', 'role-coster' ),
					__( 'Include drafts, private items and author details', 'role-coster' ),
				),
				'caution' => __( 'The export does not respect who wrote what: it contains unpublished and private content, and commenters\' email addresses. Treat it like a copy of your content database.', 'role-coster' ),
				'related' => array( 'import', 'read_private_posts' ),
			),
			'edit_dashboard'     => array(
				'title'   => __( 'Configure dashboard widgets', 'role-coster' ),
				'group'   => 'site',
				'risk'    => 'low',
				'what'    => __( 'Lets someone change the settings of widgets on the dashboard home screen.', 'role-coster' ),
				'can'     => array(
					__( 'Use the Configure link on dashboard widgets that offer one', 'role-coster' ),
				),
				'caution' => __( 'Few widgets use it today. Everyone can already rearrange and hide their own dashboard widgets without it.', 'role-coster' ),
				'related' => array( 'read' ),
			),
			'edit_files'         => array(
				'title'   => __( 'Edit files (legacy)', 'role-coster' ),
				'group'   => 'site',
				'risk'    => 'high',
				'what'    => __( 'An old capability from a file editor WordPress no longer has. WordPress itself does not check it any more.', 'role-coster' ),
				'can'     => array(
					__( 'Pass checks in older plugins that still ask for it, typically file managers', 'role-coster' ),
				),
				'caution' => __( 'Harmless on a clean install, but if a file-manager plugin relies on it, it can mean access to every file on the server. Today\'s equivalents are "edit theme code" and "edit plugin code".', 'role-coster' ),
				'related' => array( 'edit_themes', 'edit_plugins' ),
			),
		);

		return $entries;
	}
}
