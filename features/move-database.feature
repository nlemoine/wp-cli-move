Feature: Pull, push and restore the database

  Background:
    Given a WP installation in 'local'
    # The other stage: a copy with its own database and home URL, behind a path alias.
    # Its database is the second one `composer prepare-tests` grants to the test user.
    And I run `cp -R local remote`
    And I run `wp config set DB_NAME {DB_NAME}_scaffold --path=remote`
    And I run `wp db reset --yes --path=remote`
    And I run `wp core install --url=https://remote.example.com --title=Remote --admin_user=admin --admin_password=password1 --admin_email=admin@example.com --skip-email --path=remote`
    And a local/wp-cli.yml file:
      """
      "@remote":
        path: {RUN_DIR}/remote
      """

  Scenario: A dump is complete even when wp-cli.yml leaves comments out, and --no-compress
    # The completeness check reads the last comment of mysqldump.
    Given a local/wp-cli.yml file:
      """
      "@remote":
        path: {RUN_DIR}/remote
      db export:
        skip-comments: true
        compact: true
      """

    When I run `wp move pull @remote --db` from 'local'
    Then STDOUT should contain:
      """
      Success: Pulled database from @remote in
      """

    When I run `wp option get home` from 'local'
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `wp move push @remote --db --yes --no-compress` from 'local'
    Then STDOUT should contain:
      """
      Success: Pushed database to @remote in
      """

    When I run `ls .wp-move/backups` from 'local'
    Then STDOUT should match /_remote_before-push\.sql$/m

    When I run `ls -a local remote`
    Then STDOUT should not contain:
      """
      .wp-move-dump-
      """

    When I try `wp move push @remote --db --yes --disable-compress` from 'local'
    Then the return code should be 1
    And STDERR should contain:
      """
      unknown --disable-compress parameter
      """

  Scenario: A stage refuses the syncs and restores its alias forbids
    Given a local/wp-cli.yml file:
      """
      "@remote":
        path: {RUN_DIR}/remote
        move:
          forbid:
            push: [db]
      move:
        hooks:
          push:
            before:
              - touch {RUN_DIR}/before-hook-ran
      """
    And I run `wp option add move_test_value remote-value --path=remote`
    And a local/2026-01-01_00-00-00_remote_before-push.sql file:
      """
      -- Dump completed
      """

    When I try `wp move push @remote --db --yes` from 'local'
    Then the return code should be 1
    And STDERR should contain:
      """
      @remote forbids pushing database to it (`forbid.push` in the `move` settings of its alias), nothing was synced.
      """
    # Refused before anything runs: no hook, no backup.
    And the {RUN_DIR}/before-hook-ran file should not exist
    And the local/.wp-move directory should not exist

    When I try `wp move push @remote --db --dry-run` from 'local'
    Then the return code should be 1
    And STDERR should contain:
      """
      @remote forbids pushing database to it (`forbid.push` in the `move` settings of its alias), nothing was synced.
      """

    When I try `wp move restore --file=2026-01-01_00-00-00_remote_before-push.sql --yes` from 'local'
    Then the return code should be 1
    And STDERR should contain:
      """
      @remote forbids pushing database to it (`forbid.push` in the `move` settings of its alias), so `wp move restore` does not write to it either.
      """

    When I run `wp option get move_test_value --path=remote`
    Then STDOUT should be:
      """
      remote-value
      """

    # Other contents still go, without asking for the database.
    When I run `wp move push @remote --plugins --yes` from 'local'
    Then STDOUT should contain:
      """
      Success: Pushed plugins to @remote in
      """

    When I run `wp move pull @remote --db` from 'local'
    Then STDOUT should contain:
      """
      Success: Pulled database from @remote in
      """

  Scenario: A forbidden content refuses the whole sync, in both directions
    Given a local/wp-cli.yml file:
      """
      "@remote":
        path: {RUN_DIR}/remote
        move:
          forbid:
            push: [uploads]
            pull: [plugins]
      """
    And I run `wp db export local/2026-01-01_00-00-00_remote_before-push.sql --path=remote`

    # The contents synced without a flag, then every content.
    When I try `wp move push @remote --yes` from 'local'
    Then the return code should be 1
    And STDERR should contain:
      """
      @remote forbids pushing uploads to it (`forbid.push` in the `move` settings of its alias), nothing was synced.
      """

    When I try `wp move push @remote --all --yes` from 'local'
    Then the return code should be 1
    And STDERR should contain:
      """
      @remote forbids pushing uploads to it
      """

    When I try `wp move pull @remote --db --plugins` from 'local'
    Then the return code should be 1
    And STDERR should contain:
      """
      @remote forbids pulling plugins from it (`forbid.pull` in the `move` settings of its alias), nothing was synced.
      """
    And the local/.wp-move directory should not exist

    When I run `wp move pull @remote --db` from 'local'
    Then STDOUT should contain:
      """
      Success: Pulled database from @remote in
      """

    # Pushing the database is allowed, so is a restore.
    When I run `wp move restore --file=2026-01-01_00-00-00_remote_before-push.sql --yes` from 'local'
    Then STDOUT should contain:
      """
      Success: Restored the database of @remote from 2026-01-01_00-00-00_remote_before-push.sql in
      """

  Scenario: Excluded tables are left out of a pull
    Given a local/wp-cli.yml file:
      """
      "@remote":
        path: {RUN_DIR}/remote
      move:
        database:
          exclude:
            - '*_move_log'
      """
    And I run `wp db query "CREATE TABLE wp_move_log (entry VARCHAR(20)); INSERT INTO wp_move_log VALUES ('remote')" --path=remote`
    And I run `wp db query "CREATE TABLE wp_move_log (entry VARCHAR(20)); INSERT INTO wp_move_log VALUES ('local')"` from 'local'
    And I run `wp option add move_test_value remote-value --path=remote`

    When I run `wp move pull @remote --db` from 'local'
    Then STDOUT should contain:
      """
      1 table left out: wp_move_log
      """

    When I run `wp option get move_test_value` from 'local'
    Then STDOUT should be:
      """
      remote-value
      """

    When I run `wp db query "SELECT entry FROM wp_move_log" --skip-column-names` from 'local'
    Then STDOUT should be:
      """
      local
      """

  Scenario: Older backups beyond the number kept are removed
    Given a local/wp-cli.yml file:
      """
      "@remote":
        path: {RUN_DIR}/remote
      move:
        backups:
          keep: 1
      """
    And a local/.wp-move/backups/2026-01-01_00-00-00_local_before-push.sql.gz file:
      """
      an older backup
      """
    And a local/.wp-move/backups/2026-01-01_00-00-00_remote_before-push.sql.gz file:
      """
      a backup of another stage
      """

    When I run `wp move pull @remote --db` from 'local'
    Then STDOUT should contain:
      """
      Remove an older backup of @local
      """
    And the local/.wp-move/backups/2026-01-01_00-00-00_local_before-push.sql.gz file should not exist
    And the local/.wp-move/backups/2026-01-01_00-00-00_remote_before-push.sql.gz file should exist

    When I run `ls .wp-move/backups` from 'local'
    Then STDOUT should match /_local_before-pull-from-remote\.sql\.gz$/m

  Scenario: Pull the database from another install
    Given I run `wp option add move_test_link https://remote.example.com/page --path=remote`
    And I run `wp post create --post_title="Remote post" --post_status=publish --path=remote`
    And a local/dump.sql file:
      """
      -- A dump of the user, not a temporary one.
      """

    When I run `wp move pull @remote --db` from 'local'
    Then STDOUT should contain:
      """
      Success: Pulled database from @remote in
      """
    And STDOUT should match /^ +\d+ replacements?$/m
    And the local/dump.sql file should be:
      """
      -- A dump of the user, not a temporary one.
      """

    When I run `wp post list --field=post_title` from 'local'
    Then STDOUT should contain:
      """
      Remote post
      """

    When I run `wp option get move_test_link` from 'local'
    Then STDOUT should be:
      """
      https://example.com/page
      """

    When I run `wp option get home` from 'local'
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `ls .wp-move/backups` from 'local'
    Then STDOUT should match /^\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}_local_before-pull-from-remote\.sql\.gz$/
    And the local/.wp-move/backups/.gitignore file should exist

    When I run `wp option get home --path=remote`
    Then STDOUT should be:
      """
      https://remote.example.com
      """

  Scenario: Pull from an alias whose url has a trailing slash
    Given a local/wp-cli.yml file:
      """
      "@remote":
        path: {RUN_DIR}/remote
        url: https://remote.example.com/
      """
    And I run `wp option add move_test_link https://remote.example.com/page --path=remote`

    When I run `wp move pull @remote --db` from 'local'
    Then STDOUT should contain:
      """
      Success: Pulled database from @remote in
      """

    When I run `wp option get move_test_link` from 'local'
    Then STDOUT should be:
      """
      https://example.com/page
      """

    When I run `wp option get home` from 'local'
    Then STDOUT should be:
      """
      https://example.com
      """

  Scenario: Push the database to another install
    Given I run `wp option add move_test_link https://example.com/page` from 'local'
    And I run `wp post create --post_title="Local post" --post_status=publish` from 'local'

    When I run `wp move push @remote --db --yes` from 'local'
    Then STDOUT should contain:
      """
      Success: Pushed database to @remote in
      """

    When I run `wp post list --field=post_title --path=remote`
    Then STDOUT should contain:
      """
      Local post
      """

    When I run `wp option get move_test_link --path=remote`
    Then STDOUT should be:
      """
      https://remote.example.com/page
      """

    When I run `wp option get home --path=remote`
    Then STDOUT should be:
      """
      https://remote.example.com
      """

    # The local database is rewritten for the export, then put back.
    When I run `wp option get move_test_link` from 'local'
    Then STDOUT should be:
      """
      https://example.com/page
      """

    When I run `wp option get home` from 'local'
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `ls .wp-move/backups` from 'local'
    Then STDOUT should match /^\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}_remote_before-push\.sql\.gz$/

  Scenario: A push without a yes pushes nothing
    Given I run `wp option add move_test_link https://example.com/page` from 'local'

    When I try `wp move push @remote --db < /dev/null` from 'local'
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No answer could be read. Pass --yes to skip the confirmation.
      """
    And the local/.wp-move directory should not exist

    When I try `wp option get move_test_link --path=remote`
    Then the return code should be 1

    When I run `echo n | wp move push @remote --db` from 'local'
    Then the return code should be 0
    And STDOUT should contain:
      """
      The database of @remote will be overwritten. Continue? [y/n]
      """
    And STDOUT should not contain:
      """
      Success:
      """
    And the local/.wp-move directory should not exist

    When I try `wp option get move_test_link --path=remote`
    Then the return code should be 1

  Scenario: Restore the backup taken before a pull
    Given I run `wp option add move_test_value local-value` from 'local'
    And I run `wp option add move_test_value remote-value --path=remote`
    And I run `wp move pull @remote --db` from 'local'
    And I run `wp option get move_test_value` from 'local'
    And STDOUT should be:
      """
      remote-value
      """
    And I run `ls .wp-move/backups` from 'local'
    And save STDOUT as {BACKUP}

    When I run `wp move restore --file={BACKUP}` from 'local'
    Then STDOUT should contain:
      """
      Success: Restored the database of @local from {BACKUP} in
      """

    When I run `wp option get move_test_value` from 'local'
    Then STDOUT should be:
      """
      local-value
      """

    When I run `wp option get home` from 'local'
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `ls .wp-move/backups` from 'local'
    Then STDOUT should match /_local_before-restore\.sql\.gz$/m
