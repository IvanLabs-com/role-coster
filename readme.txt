=== Role-Coster ===
Contributors: aimagician
Tags: user roles, capabilities, permissions, access control, role editor
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Custom roles, a plain-language guide to every capability, and page-level access rules with expiry dates. Dashboard and WP-CLI.

== Description ==

WordPress roles are all-or-nothing: an Author can edit every post they wrote, an Editor can edit everything. And the capability names behind those roles, such as `unfiltered_html` or `promote_users`, tell you very little about what they actually unlock.

Role-Coster fixes both. It lets you give someone access to exactly the pages they need, and it explains every permission in plain language before you grant it.

Full guide with screenshots: https://ivanlabs.com/wordpress/role-coster/

= What you can do =

* **Custom roles** - create your own roles, blank or as a copy of an existing one, with a name and slug you choose. Rename them, duplicate them, tick capabilities on and off, add your own custom capabilities, and delete them safely with users moved to another role.
* **Capability guide** - every capability has an info icon that opens an explanation: what it does, what someone can do with it, how risky it is, which roles have it and what it is usually combined with. Custom post types are explained too.
* **Capability reference** - a searchable list of every capability on the site, filterable by risk. Search by what you want to allow ("password", "publish") rather than by code name.
* **Access rules** - let a role, or one user, edit specific pages or posts. Turn on "nothing else" and that is all they can touch: other content is blocked and they cannot create new items.
* **Expiry dates** - give a rule an end date for temporary access, such as a freelancer who may edit one page for two weeks.
* **Risk overview** - see at a glance which roles hold high-risk and critical capabilities, and get a heads-up when a role other than Administrator can take over the site.
* **Test access** - pick a user and a page and see whether they can edit, publish or delete it, with the reason.
* **Export and import** - move roles and rules between sites as one file. Rules find their pages by address, so the same file works on staging and production.
* **Reset** - put a built-in role back to WordPress defaults without touching the others.
* **WP-CLI** - everything above is available as `wp rolecoster` commands, so it can be scripted and deployed.

Safety rails are built in: the Administrator role cannot be deleted, locked down, or stripped of the capabilities needed to run the site, and you cannot save or import a change that would lock yourself out.

= Example =

Let authors edit and publish the "Opening hours" page (ID 42), and nothing else:

`wp rolecoster rule set role:author --posts=42 --actions=edit,publish --lockdown`

Temporary access for a freelancer:

`wp rolecoster rule set user:sam --posts=42 --lockdown --expires="+2 weeks"`

= WP-CLI commands =

* `wp rolecoster role list | create | rename | reset | delete`
* `wp rolecoster cap list | add | remove | search | explain`
* `wp rolecoster rule list | get | set | allow | revoke | expire | delete`
* `wp rolecoster check <user> <edit|publish|delete> <post-id>` - is it allowed, and why
* `wp rolecoster audit [--strict]` - which roles hold risky capabilities; `--strict` fails a deployment check when a non-administrator role holds a critical one
* `wp rolecoster export > roles.json` and `wp rolecoster import <file> [--dry-run]`

Run any command with `--help` for details and examples.

= How "nothing else" works =

A locked-down user can only edit, publish or delete the items on their list. Posts, pages and custom post types with an admin screen are covered. They can still read the site, upload media, and manage media they uploaded themselves. Lockdown is about content: it does not remove other things a role allows, such as managing categories or users. Use the role's capabilities for those.

= When several rules apply to one person =

Someone can have a rule of their own and also hold roles that have rules. They combine like this:

* Rules add up: the person gets the listed content of every rule that applies to them. Each rule keeps its own permissions for its own pages.
* "Nothing else" is sticky: if any applicable rule has it, the person is locked down. Adding a rule never unlocks anyone by accident.

= What happens when a rule expires =

Access to the pages listed in that rule ends. If the rule has "nothing else" turned on, the lockdown stays in force until you delete the rule, so a temporary collaborator does not gain wider access on the expiry date.

= Made by IvanLabs =

Role-Coster is free and built by Ivan Popov at [IvanLabs](https://ivanlabs.com/), an advisory practice for teams running revenue-critical web platforms: platform audits, and oversight of migrations and redesigns. More WordPress tools and field notes are at [ivanlabs.com/wordpress](https://ivanlabs.com/wordpress/).

== Installation ==

1. Install Role-Coster from the Plugins screen, or upload it to `/wp-content/plugins/`.
2. Activate it.
3. Go to Users > Role-Coster.

== Frequently Asked Questions ==

= What happens to my roles if I remove the plugin? =

Roles and capabilities are standard WordPress data and stay exactly as you left them. Access rules stop applying when the plugin is deactivated and are deleted when the plugin is deleted.

= Can a rule apply to one person only? =

Yes. A rule applies either to everyone with a role or to a single user.

= Does it work with custom post types? =

Yes. Any post type that has an admin screen can be listed in a rule and is covered by "nothing else". Its capabilities are also explained in the capability guide, using the post type's own name.

= I changed a role and regret it. Can I undo it? =

For the five roles that come with WordPress, open the role and choose "Reset to WordPress defaults". For everything else, download an export from the Tools tab before you experiment and import it to go back.

= Can I use the same setup on several sites? =

Yes. Export on one site and import on the others, from the Tools tab or with `wp rolecoster export` and `wp rolecoster import`. Importing never deletes anything, and "Preview only" shows what would change first.

= Who can use Role-Coster? =

Anyone with the `manage_options` capability, which normally means site administrators. Developers can choose a different capability with the `rolecoster_manage_capability` filter. People who get the screen that way can only hand out capabilities their own role already has, cannot change a role that is more powerful than theirs, and cannot change rules that apply to themselves.

On multisite, each site's administrators manage their own site's roles. Network capabilities, such as `manage_network_users`, can only be handed out by a network administrator.

= Does the plugin contact any outside service? =

No. Everything runs on your site. The only outside links are the ones you click yourself.

== Screenshots ==

1. Editing a role, with the capability guide explaining the selected capability.
2. The searchable capability reference, filterable by risk.
3. Access rules, and the access tester explaining what a user can do and why.
4. Roles at a glance, with a risk summary for each.

== Changelog ==

= 1.0.3 =
* Resetting a role is now saved in a single step. Every other role stays exactly as it is while the reset runs.

= 1.0.2 =
* `wp rolecoster export` now prints to standard output only; redirect it to save a file (`wp rolecoster export > roles.json`). The `--file` option has been removed.
* Resetting a role that is the default role for new users no longer changes that setting to Subscriber.

= 1.0.1 =
* Rule editor: the page picker now finds drafts, scheduled and private items, and accepts an ID.
* "Include child pages" now works for every content type that has an admin screen.
* Role management can be handed to non-administrators more precisely with the `rolecoster_manage_capability` filter. See "Who can use Role-Coster?" in the FAQ.
* Multisite: network capabilities are managed by network administrators.
* Capability names registered by other plugins are kept exactly as they are.
* Clearer messages when a role slug or capability name is not valid.
* Administrator is no longer offered as the destination when moving users off a deleted role.

= 1.0.0 =
* First release: custom roles, capability guide and searchable reference, access rules with expiry dates, risk overview, access tester, export and import, role reset, WP-CLI commands.
