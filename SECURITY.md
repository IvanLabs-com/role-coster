# Security policy

Role-Coster controls who can do what on a WordPress site, so security reports are taken seriously and handled privately.

## Reporting a vulnerability

**Please do not open a public issue for a security problem.**

Report it privately through GitHub:

1. Go to the [Security tab](https://github.com/IvanLabs-com/role-coster/security) of this repository.
2. Choose **Report a vulnerability**.
3. Describe what you found.

Only the maintainer can see the report. You can also open it directly: [new private report](https://github.com/IvanLabs-com/role-coster/security/advisories/new).

A good report includes:

- The Role-Coster version, and the WordPress and PHP versions.
- What an attacker needs to start with (no account, a subscriber account, an editor account, and so on).
- Steps to reproduce, or a proof of concept.
- What the attacker gains.

## What to expect

- An acknowledgement within a few working days.
- An assessment, and a fix for confirmed problems as a priority, released as a new version.
- Credit in the release notes and the security advisory, unless you would rather stay anonymous.

Please give a reasonable amount of time for a fix to be released before publishing details.

## Supported versions

Security fixes are made to the latest released version. Please update before reporting, in case the problem is already fixed.

| Version | Supported |
| --- | --- |
| Latest release | Yes |
| Older releases | No |

## In scope

Anything that lets someone do more than their role and access rules allow, for example:

- Editing, publishing, deleting or creating content that an access rule should block.
- Changing roles, capabilities or access rules without the permission to manage them.
- Bypassing a lockdown or an expired rule.
- Cross-site scripting, request forgery or injection in the plugin's screens or commands.
- An import file that grants more than it appears to, or that locks administrators out.

## Out of scope

- Actions that require an administrator account, since administrators can already do these things in WordPress.
- Problems in WordPress itself or in other plugins and themes. Report those to their own maintainers.
- Sites running a modified copy of the plugin.

## How this repository is protected

- Private vulnerability reporting, secret scanning with push protection, and Dependabot alerts are enabled.
- Code scanning runs on every change.
- The `main` and `dev` branches and the release tags cannot be force-pushed or deleted, and both branches accept signed commits only.
- `main` changes only through a pull request whose checks have passed.
- Workflows run with read-only permissions and use actions pinned to exact commits.
