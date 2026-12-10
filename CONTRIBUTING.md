# Contributing

Thanks for taking the time. Bug reports, ideas and pull requests are all welcome.

## Reporting a bug or suggesting something

Open an [issue](https://github.com/IvanLabs-com/role-coster/issues/new/choose). For bugs, the template asks for the details that make a problem reproducible.

**Security problems are different.** Please report them privately, as described in [SECURITY.md](SECURITY.md), not in a public issue.

## Working on the code

There is no build step. The plugin is plain PHP, CSS and JavaScript.

1. Copy or link this folder into `wp-content/plugins/role-coster` on a development site and activate it.
2. Make your change.
3. Check it:
   - `php -l` on any PHP file you touched (CI does this on PHP 7.4, 8.1 and 8.4).
   - The [Plugin Check](https://wordpress.org/plugins/plugin-check/) plugin should report no errors or warnings (CI runs it too).
   - Try the change in the dashboard and, where it applies, with `wp rolecoster`.

A few conventions the code follows:

- Rules live in the service classes (`Roles`, `Scopes`, `Portability`), which return `true` or a `WP_Error`. The dashboard and WP-CLI are thin layers over them, so both behave the same.
- Everything is prefixed: namespace `RoleCoster`, options and hooks `rolecoster_`, text domain `role-coster`.
- Output is escaped where it is printed, input is sanitised where it is read, and every form handler checks both a capability and a nonce.
- PHP 7.4 and WordPress 6.2 are the minimum, so newer language features and functions are out.
- Anything that changes who can do what should fail safe: when in doubt, deny.

## Pull requests

- Keep each pull request to one change.
- Say what it does and how you tested it.
- Commits to `main` are signed, so pull requests are merged by the maintainer.

## Licence

By contributing you agree that your contribution is licensed under GPL-2.0-or-later, the same as the project.
