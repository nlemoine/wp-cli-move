# wp-cli-move

[![Latest Version](https://img.shields.io/github/release/nlemoine/wp-cli-move.svg?style=flat-square)](https://github.com/nlemoine/wp-cli-move/releases)
[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](https://github.com/nlemoine/wp-cli-move/blob/main/LICENSE)
[![Build Status](https://img.shields.io/github/actions/workflow/status/nlemoine/wp-cli-move/code-quality.yml?style=flat-square&branch=main)](https://github.com/nlemoine/wp-cli-move/actions/workflows/code-quality.yml?query=branch%3Amain++)
[![Total Downloads](https://img.shields.io/packagist/dt/n5s/wp-cli-move.svg?style=flat-square)](https://packagist.org/packages/n5s/wp-cli-move/stats)

Sync your WordPress content (database, uploads, themes, plugins, mu-plugins and languages) between stages using the power of WP-CLI aliases.

## Install

Using composer:

```sh
composer require n5s/wp-cli-move --dev
```

Using `wp package install`:

```sh
wp package install nlemoine/wp-cli-move:^1.0
```

## Requirements

The requirements must be met on both stages.

- SSH access
- WP-CLI 2.12 or 3.x
- mysql/mysqldump
- rsync
- gzip (optional, can be turned off with `--no-compress`)

The stage you run `wp move` from also needs PHP 8.2 or later.

On a stage reached over SSH, the paths of the synced directories (uploads, themes...) may only hold letters, digits and `_ @ % + = : , . / ~ -`: some rsync versions (openrsync, the macOS default, and GNU rsync before 3.2.4) pass the remote path to the remote shell unquoted, so a path with a space is refused.

Before running commands, make sure you have WP-CLI aliases set up. This can be done either with the [`wp cli alias`](https://developer.wordpress.org/cli/commands/cli/alias/) command or by editing your `wp-cli.yml` file.

Once you're done, quickly check that remote WP-CLI commands work as expected:

```sh
wp @your-alias option get home

# It should print your alias home URL
https://example.org
```

For more information about alias configuration, refer to the following WP-CLI documentation:

- https://make.wordpress.org/cli/handbook/guides/running-commands-remotely/#aliases
- https://make.wordpress.org/cli/handbook/references/config/

### SSH settings

`wp-cli-move` runs its own `ssh` and `rsync` commands next to the `wp @alias` ones (to stream database dumps and sync directories). They use the same alias SSH settings as WP-CLI:

- `ssh`: user, host and port
- `key`, `proxyjump` and `ssh_config`, set on the alias or, with WP-CLI 3, at the root of the configuration for all aliases
- `ssh-args` (WP-CLI 3), written as a list, one argument per item. Like WP-CLI, `ssh-args` written as a single string are ignored.

```yaml
key: ~/.ssh/id_ed25519

"@production":
  ssh: deploy@example.org/var/www/example.org
  ssh-args:
    - -oControlMaster=auto
    - -oControlPath=~/.ssh/cm-%r@%h:%p
```

Global parameters given to `wp move` (e.g. `--ssh-args`, `--debug`) are passed on to the `wp @alias` commands, except the ones that point to the local install (`--path`, `--url`, `--user`, `--ssh`, `--http`, `--require`, `--exec`, `--prompt`) and `--quiet`, as `wp move` reads what these commands print.

Other schemes (`docker`, `docker-compose`, `vagrant`...) are left to WP-CLI for remote commands, directories (uploads, themes...) can only be synced over SSH.

## Usage

Depending on the sync direction, use either the `pull` or `push` commands.

```sh
wp move pull/push [<alias>] [--db] [--uploads] [--themes] [--plugins] [--mu-plugins] [--languages] [--all] [--no-compress] [--dry-run] [--verbose] [--skip-hooks]
```

To put a database backup back, use `wp move restore` (see [Restoring a backup](#restoring-a-backup)).

A push overwrites the content of another stage, so it asks for confirmation first. Pass `--yes` to skip the question, e.g. in a script: without it, a push that cannot read an answer (no terminal, nothing piped) fails instead of doing nothing.

Without a content flag, the database and uploads are synced. Content flags can be combined, e.g. `--db --plugins`, and `--all` syncs everything.

Note that the `<alias>` argument is optional. Configured aliases will be shown in a menu to choose from if left empty.

> [!CAUTION]
> Just like any tool that manipulates your data, it's **always a good idea to make a backup before running commands**.
>
> Especially when syncing directories (uploads, themes, plugins...), which uses the `rsync` command with the `--delete` flag under the hood and can wipe all your media files or plugins if used incorrectly.
>
> A symbolic link that points outside the synced directory (e.g. a plugin linked from a development checkout) is copied as the files it points to, a relative link inside the directory stays a link.
>
> **Be sure to know what you're doing.**

### Options

Both `pull` and `push` commands use the same options.

- `[<alias>]`: The alias you want to sync with.
- `--db`: Sync only the database.
- `--uploads`: Sync only the uploads.
- `--themes`: Sync only the themes.
- `--plugins`: Sync only the plugins.
- `--mu-plugins`: Sync only the must-use plugins.
- `--languages`: Sync only the languages.
- `--all`: Sync the database and every content directory.
- `--no-compress`: Do not compress the database dumps: backups are written as `.sql`, and a push sends the database uncompressed. A pull receives the database through `wp @alias`, which `wp-cli-move` does not compress. To compress it, turn on SSH compression: `Compression yes` for the host in `~/.ssh/config`, or `-C` in the `ssh-args` of the alias (WP-CLI 3 only).
- `--dry-run`: Print the command sequence without making any changes.
- `--verbose`: Print the commands being run under each step. What the commands printed is shown with WP-CLI's `--debug` (or `--debug=move` for `wp move` alone).
- `--yes`: Answer yes to the confirmation message (`push` only).
- `--skip-hooks`: Do not run the [hooks](#hooks) declared in `wp-cli.yml`.

Each step is printed on one line once it is over. When the step has something to tell, one more line follows: the backup file and its size, how many files were transferred and deleted, how many replacements were made, the last line a hook printed.

In a terminal, the running step is shown live on its own line, with the time elapsed and the last line printed by the command (e.g. the file `rsync` is transferring). It is replaced by the step's final line once the step is over.

### Themes, plugins, mu-plugins and languages

Each directory is the one WordPress itself reports on each stage (the themes root, `WP_PLUGIN_DIR`, `WPMU_PLUGIN_DIR`, `WP_LANG_DIR`), so custom `WP_CONTENT_DIR` layouts (Bedrock and others) work, even when the two stages differ.

A directory is mirrored, like uploads: files that are missing on the source are deleted on the destination. A plugin you only have on the destination is gone after a sync. Run the command with `--dry-run` first if you are not sure.

A pull only mirrors a directory strictly inside the project (the directory of your `wp-cli.yml`, or the WordPress root without one). The upload path of the local install is read from the database just pulled, and an `upload_path` option would point anywhere: `.` is the WordPress root, an absolute path anywhere on your machine. The pull stops with an error when the directory is the root of the project, outside of it, holds a WordPress install (`wp-load.php` or `wp-config.php`) or the backups directory, or goes up with `..` right after a link. A directory linked from inside the project is fine.

`.git/`, `node_modules/` and `.DS_Store` are excluded. Excluded files are neither sent nor deleted on the destination.

When the directory does not exist on the source (mu-plugins and languages often don't), nothing is synced and the destination is left as it is.

On a project that installs themes and plugins with Composer, you usually don't need these flags: deploy the code and sync the database and uploads.

### Backups

Each time you sync or restore a database, `wp-cli-move` backs up the database about to be overwritten on the local install first (a local database dump when pulling, a remote database dump when pushing, the database of the stage restored when restoring).

Backups are stored in `.wp-move/backups` at the project root (the directory of your `wp-cli.yml`, or the WordPress root without one) and named after the UTC date, the stage backed up and why, so they sort chronologically:

```
2026-12-03_11-41-48_local_before-pull-from-production.sql.gz   # the local database, before a pull from @production
2026-12-03_11-41-48_production_before-push.sql.gz              # the database of @production, before a push
2026-12-03_11-41-48_production_before-restore.sql.gz           # the database of @production, before a restore
```

The extension is `.sql` with `--no-compress`. Use [`wp move restore`](#restoring-a-backup) to put a backup back.

Set another directory with the `move.backups.path` setting of `wp-cli.yml`, relative to the project root, absolute, or in your home directory (`~/backups/example`):

```yaml
move:
  backups:
    path: ../backups
```

Backups pile up: set `move.backups.keep` to keep only the newest ones of each stage. Once a pull, a push or a restore went through, the older backups of the stage backed up beyond that number are removed. After a failure nothing is removed: the older backup may be the last good one. Since backup names do not tell the project, use `keep` only with a backups directory of its own. Backups of other stages, files of previous versions and other files of the directory are never touched, nor the backup `wp move restore` is restoring:

```yaml
move:
  backups:
    keep: 5
```

A backups directory is meant for one project: backup names do not tell the project, so `wp move restore` would also list the backups of other projects sharing the directory.

> [!WARNING]
> On a classic install, the project root is the web root: the default directory is inside it. Use `move.backups.path` to store your backups outside of it.

When the directory does not exist, it is created with a `.gitignore` that keeps its content out of your repository. An existing directory is left as it is.

Backups made by previous versions (`<stage>-backup_<date>.sql.gz`) stay where they were written, at the project root. They can still be restored with `--file`.

### Leaving tables out

Tables that only matter on their own stage (logs, sessions, caches) can be left out of the database sync with the `move.database.exclude` setting of `wp-cli.yml`. Give table names, or patterns with `*` and `?` as `wp db tables` reads them:

```yaml
move:
  database:
    exclude:
      - '*_actionscheduler_logs'
      - wp_wc_sessions
```

The patterns are matched against the tables of the source, prefixed or not. A table left out is not exported: the destination keeps its own copy of it, or has none when its database is created by the sync. A pattern matching no table is ignored. Backups are never cut: they hold every table.

### Forbidding a sync

A stage can refuse some syncs, often a production whose database must never be overwritten. Set `forbid` in the `move` settings of its alias, the name Wordmove uses (its per-content map of booleans is not read, write a list): `true` forbids every content, a list forbids the contents named after their flag (`db`, `uploads`, `themes`, `plugins`, `mu-plugins`, `languages`).

```yaml
'@production':
  ssh: deploy@example.com/var/www/html
  move:
    forbid:
      push: [db, uploads]
      pull: false
```

A pull or a push asking for a forbidden content stops with an error before anything runs, dry runs included: nothing is synced, not even the allowed contents. Here `wp move push @production --themes --plugins` still works. A stage that forbids pushing `db` also refuses `wp move restore`.

### Hooks

Hooks are commands run before or after a pull or a push. Declare them in `wp-cli.yml`, under the `move.hooks` setting:

```yaml
move:
  hooks:
    pull:
      after:
        - wp plugin deactivate wordfence        # runs on the local install, must succeed
        - command: wp cache flush
          where: remote                          # local (default) or remote
          raise: false                           # a failure is only a warning
    push:
      before:
        - npm run build
      after:
        - command: wp cache flush
          where: remote
```

A hook is either a command line, or a map with the `command`, `where` and `raise` keys. These are the keys of Wordmove, so the hooks of a `movefile.yml` can be pasted.

Write each command on one line: the YAML parser of WP-CLI does not read block scalars (`|`, `>`) reliably.

`where` tells where the hook runs: `local` is the install `wp move` runs in, `remote` is the alias you sync with, whatever the direction.

Hooks that only concern one alias go in a `move.hooks` setting inside that alias, with the same keys. They run when you sync with this alias, after the project-wide ones:

```yaml
'@staging':
  ssh: deploy@staging.example.com/var/www/html
  move:
    hooks:
      push:
        after:
          - command: wp option update blog_public 0
            where: remote
```

A hook that is a single `wp` command goes through WP-CLI and the alias, so it works even when `wp` is not on the remote `PATH`. Anything else (another program, several commands, a pipe, a redirection, a `$(...)` substitution, backticks or a variable outside single quotes) is a shell command line, run by the shell of the stage from the root of the install. For instance `wp post delete $(wp post list --post_type=revision --format=ids) --force` with `where: remote` runs entirely on the remote, which needs `wp` on its `PATH` then.

Before hooks run after the confirmation, before anything is written. After hooks run once everything else succeeded. Hooks run in the order they are declared, whatever you sync (`--db`, `--uploads`).

When a hook fails, the command stops with an error and the next hooks do not run. A failed after hook does not undo the sync: the error says what was synced before it failed. With `raise: false`, a failure is only a warning and the command goes on.

A dry run lists the hooks without running them. Pass `--skip-hooks` to run a pull or a push without its hooks. `wp move restore` runs no hook.

### Restoring a backup

```sh
wp move restore [<alias>] [--file=<file>] [--dry-run] [--verbose] [--yes]
```

Restores a database backup into the stage it was taken from. A backup already holds the URLs of its own stage, so there is no search-replace. The current database of that stage is backed up first (`..._before-restore.sql.gz`), or created if it does not exist yet, as on a pull or a push.

Without `--file`, a menu lists the backups of the backups directory, newest first. Each entry shows the date (UTC), the stage, why the backup was taken and the file size:

```
  1. 2026-12-03 11:41:48 UTC  @local       before a pull from @production  4.2 MB
  2. 2026-12-02 09:05:00 UTC  @production  before a push                   12.8 MB
```

Other files of the directory are ignored. Give an alias to only list the backups of that stage:

```sh
wp move restore production
```

The backup decides the stage: a backup of `@production` is always restored into `@production`. With `--file`, the file is looked up as given (relative to the current directory, or absolute), then in the backups directory:

```sh
wp move restore --file=2026-12-02_09-05-00_production_before-push.sql.gz
```

- When the file name tells the stage (a backup of this version or of a previous one), the file is restored into that stage. An alias naming another stage is an error.
- Any other `.sql` or `.sql.gz` file tells nothing, the alias is required and decides the stage: `wp move restore staging --file=export.sql.gz`.
- A backup of a previous version (`production-backup_2025-06-01_10-00-00.sql.gz` at the project root) can only be restored with `--file`: `wp move restore --file=production-backup_2025-06-01_10-00-00.sql.gz`.

Restoring another stage asks for confirmation first, as a push does (`The database of @production will be overwritten. Continue?`). Pass `--yes` to skip the question. Restoring the local install does not ask: its current database is backed up first.

`--dry-run` and `--verbose` work as on `pull` and `push`.

### Syncing to a fresh install

The destination does not need a working WordPress install, only its files and a `wp-config.php` with valid database credentials. If its database does not exist yet, it is created (`wp db create`) instead of backed up, and directories (uploads, themes...) are synced once the database is in place.

Its home URL cannot be read from an empty database though, set it in the configuration:

```yaml
# Pulling into a fresh local install: wp-cli.yml (or --url)
url: https://example.test

# Pushing to a fresh remote install: the alias
"@staging":
  ssh: deploy@example.org/var/www/staging
  url: https://staging.example.org
```

A `WP_HOME` constant works too, even when `wp-config.php` reads it from the environment (e.g. a `.env` file).

### URL replacement

After a database sync, the source home URL is replaced with the destination one (`wp search-replace`) in every table sharing the install prefix (`--all-tables-with-prefix`), not only the WordPress core tables. Plugin tables that are not registered on `$wpdb` (e.g. Yoast indexables) are covered too.

If several installs share the same database, make sure one prefix does not start with another (e.g. `wp_` and `wp_staging_`): tables of the other install would match too.

When pushing, the URLs are replaced in the local database before it is exported, then the local database is put back as it was. This also happens when the push fails or is interrupted (`Ctrl-C`, with the `pcntl` PHP extension). If the local database could not be put back, the error tells which file to import.

### Multisite

Multisite installations are supported. In addition to the home URL replacement, `wp-cli-move` will:

- bootstrap WordPress with the source URL (`--url=...`): right after an import, the database does not match the configured `DOMAIN_CURRENT_SITE` anymore, WordPress could not load otherwise
- run every replacement on the tables of all the sites of the network, as they share the base prefix: a link to a site from another site's content is replaced too
- on subdomain networks, run dedicated replacements for each site (`https://en.example.org` → `https://en.example.test`), for its `http` and its `https` links: WordPress creates these sites with an `http` URL, even on an `https` network. Each one goes through all the tables, so this step takes longer on a network with many sites
- replace the bare domain (e.g. `example.org` → `example.test`) in the `wp_site` and `wp_blogs` tables **only**: email addresses or domain mentions in content are left untouched

Network types:

- **Subdirectory** networks are fully covered.
- **Subdomain** networks are covered as long as domains are renamed consistently between stages (`en.example.org` on production is expected to be `en.example.test` locally).
- **Domain mapped** sites are skipped with a warning: there is no way to guess their destination domain. Sites with custom mapped domains keep them after a sync.

### Examples

### Pulling content

Pull your production content to your local environment:

```sh
wp move pull @production
```

> [!TIP]
> Using `@` as declared in `wp-cli.yml` is optional. For example, `production` and `@production` will resolve the same alias.

### Pushing content

Push your local content to your staging environment:

```sh
wp move push staging
```

## Compatibility

The commands, their options and the `move` settings of `wp-cli.yml` are the public interface of this package: they follow [semantic versioning](https://semver.org/). The PHP classes are internal and can change in any release, do not build on them.

### Upgrading from 0.x

- `--disable-compress` is now `--no-compress`. The old flag is refused as an unknown parameter.
- A push or a restore without `--yes` that cannot read an answer (no terminal, empty input) fails with exit code 1. It used to exit 0 without doing anything.

## Credits

This WP-CLI package aims to replace the (still working but unmaintained) awesome [Wordmove](https://github.com/welaika/wordmove) Ruby gem 💎. It has been a time and life saver for many years. I'll be forever grateful to [@alessandro-fazzi](https://github.com/alessandro-fazzi) for creating it! 🙌

Although [Wordmove](https://github.com/welaika/wordmove) is a great and handy tool for your daily WordPress work, some reasons led me to come with a simpler, more WordPress flavoured alternative:

- It has become harder to easily install the gem over the years as the required Ruby version has been deprecated, especially for non-Ruby developers (at least for me).
- Most importantly, [an idea I submitted years ago](https://github.com/welaika/wordmove/issues/601#issue-612726521) has never been implemented. This feature would remove a lot of tedious configuration setup (database credentials, etc.).
- It's written in Ruby 😄
