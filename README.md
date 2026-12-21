<p align="center">
  <img src=".wordpress-org/banner-1544x500.png" alt="Role-Coster: roles, capabilities and page-level access for WordPress" width="772">
</p>

<p align="center"><a href="https://wordpress.org/plugins/role-coster/">Get it on WordPress.org</a> · <a href="https://ivanlabs.com/wordpress/role-coster/">Website and guide</a> · <a href="#wp-cli">WP-CLI</a> · <a href="#development">Development</a> · <a href="SECURITY.md">Security</a> · <a href="CONTRIBUTING.md">Contributing</a></p>

# Role-Coster

A WordPress plugin for managing roles and permissions that explains itself.

WordPress roles are all-or-nothing: an Author can edit every post they wrote, an Editor can edit everything. And capability names such as `unfiltered_html` or `promote_users` say very little about what they actually unlock.

Role-Coster fixes both. It lets you give someone access to exactly the pages they need, and it explains every permission in plain language before you grant it. Everything works from the dashboard and from WP-CLI.

## Features

- **Custom roles** — create, copy, rename and delete roles; tick capabilities on and off; add your own custom capabilities.
- **Capability guide** — an explanation for every capability: what it does, what someone can do with it, how risky it is, which roles have it. Custom post types are explained too.
- **Capability reference** — a searchable list of every capability on the site, filterable by risk. Search "password" and find `edit_users`.
- **Access rules** — let a role or a single user edit specific pages or posts, optionally *and nothing else*.
- **Expiry dates** — temporary access that ends by itself.
- **Risk overview** — see which roles hold critical capabilities, and get warned when a non-administrator role could take over the site.
- **Test access** — pick a user and a page, see what they can do and why.
- **Export and import** — move roles and rules between sites as one JSON file. Rules find pages by address, not ID, so the same file works on staging and production.
- **Reset** — put a built-in role back to WordPress defaults without touching the others.

Safety rails are built in: the Administrator role cannot be deleted, locked down or stripped of what it needs to run the site, and you cannot save or import a change that would lock yourself out.

## Screenshots

| Editing a role with the capability guide | Searchable capability reference |
| --- | --- |
| ![Role editor](.wordpress-org/screenshot-1.jpg) | ![Capability reference](.wordpress-org/screenshot-2.jpg) |

| Access rules and the access tester | Roles with a risk summary |
| --- | --- |
| ![Access rules](.wordpress-org/screenshot-3.jpg) | ![Roles](.wordpress-org/screenshot-4.jpg) |

## Install

Role-Coster is in the WordPress.org plugin directory: [wordpress.org/plugins/role-coster](https://wordpress.org/plugins/role-coster/).

**From the dashboard:** go to **Plugins → Add New**, search for "Role-Coster", then install and activate it. Updates arrive the usual way after that.

**With WP-CLI:**

```bash
wp plugin install role-coster --activate
```

**From a zip:** download it from the [latest release](../../releases/latest), then go to **Plugins → Add New → Upload Plugin**.

After activating, open **Users → Role-Coster**.

Requires WordPress 6.2 or later and PHP 7.4 or later.

## WP-CLI

```bash
# Authors may edit and publish page 42, and nothing else.
wp rolecoster rule set role:author --posts=42 --actions=edit,publish --lockdown

# A freelancer may edit page 42 for the next two weeks.
wp rolecoster rule set user:sam --posts=42 --lockdown --expires="+2 weeks"

# Can jane edit page 42, and why?
wp rolecoster check jane edit 42

# What does this capability actually allow?
wp rolecoster cap explain promote_users

# Which roles could take over the site? Fail the deploy if a non-admin role can.
wp rolecoster audit --strict

# Move the whole setup to another site.
wp rolecoster export > roles.json
wp rolecoster import roles.json --dry-run
```

| Command | What it does |
| --- | --- |
| `wp rolecoster role list \| create \| rename \| reset \| delete` | Manage roles |
| `wp rolecoster cap list \| add \| remove \| search \| explain` | Manage and look up capabilities |
| `wp rolecoster rule list \| get \| set \| allow \| revoke \| expire \| delete` | Manage access rules |
| `wp rolecoster check <user> <action> <post-id>` | Explain one access decision |
| `wp rolecoster audit [--strict]` | Report risky capabilities per role |
| `wp rolecoster export` / `import` | Move a configuration between sites |

Run any command with `--help` for details.

## How access rules behave

- **Rules add up.** A person gets the listed content of every rule that applies to them, their own and their roles'. Each rule keeps its own permissions for its own pages.
- **"Nothing else" is sticky.** If any applicable rule has it, the person is locked down. Adding a rule never unlocks anyone by accident.
- **Expiry ends access, not lockdown.** When a rule expires, its pages are no longer granted, but a lockdown stays in force until the rule is deleted. A temporary collaborator never gains wider access on the expiry date.
- **Lockdown is about content.** It covers posts, pages and custom post types. It does not remove other things a role allows, such as managing categories or users.

## Who can manage roles

The screen needs `manage_options` by default. To hand it to another capability:

```php
add_filter( 'rolecoster_manage_capability', fn() => 'manage_roles' );
```

Someone who has the screen through this filter but is not a site administrator can only hand out capabilities their own roles hold, cannot change or delete a role more powerful than theirs, and cannot change rules that apply to themselves. On multisite, network capabilities (`manage_network_*`, `create_sites` and similar) can only be handed out by a network administrator. WP-CLI is not limited, since it runs with server access, unless you pass `--user`, in which case the command acts within that user's rights.

## Development

There is no build step: the plugin is plain PHP, CSS and JavaScript.

```
role-coster.php          Bootstrap
includes/
  class-roles.php        Role and capability changes, with safety rails
  class-scopes.php       Access rule storage and how rules combine
  class-enforcer.php     Turns rules into WordPress permission decisions
  class-capabilities.php Plain-language capability reference
  class-portability.php  Export and import
  class-admin.php        Dashboard screens
  class-cli.php          WP-CLI commands
assets/                  Admin styles and scripts
.wordpress-org/          Icon, banner and screenshots for the plugin directory
```

Build the release zip:

```bash
python3 bin/build-zip.py
```

## Security

If you find a security problem, please report it privately: see [SECURITY.md](SECURITY.md). Do not open a public issue.

## Contributing

Bug reports, ideas and pull requests are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md).

For questions about using the plugin, the [support forum on WordPress.org](https://wordpress.org/support/plugin/role-coster/) is the best place.

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE).

## Credits

Built by Ivan Popov at [IvanLabs](https://ivanlabs.com/), an advisory practice for teams running revenue-critical web platforms: platform audits, and oversight of migrations and redesigns. More WordPress tools and field notes: [ivanlabs.com/wordpress](https://ivanlabs.com/wordpress/).
