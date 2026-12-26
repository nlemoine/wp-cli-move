Feature: List what a pull or a push would do without doing it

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

  Scenario: A dry run changes nothing on either side
    Given I run `wp option add move_test_value local-value` from 'local'
    And I run `wp option add move_test_value remote-value --path=remote`
    And a local/wp-content/uploads/2026/01/from-local.txt file:
      """
      local file
      """
    And a remote/wp-content/uploads/2026/01/from-remote.txt file:
      """
      remote file
      """

    When I run `wp move pull @remote --dry-run` from 'local'
    Then STDOUT should match /^Dry run: nothing is changed, the commands that would run are listed\./
    And STDOUT should contain:
      """
      wp @remote db export
      """
    And STDOUT should contain:
      """
      wp search-replace 'https://remote.example.com' 'https://example.com' --all-tables-with-prefix --format=count
      """
    And STDOUT should contain:
      """
      rsync
      """
    And STDOUT should contain:
      """
      Success: Dry run complete, nothing was changed.
      """

    # A flag given twice with a value reaches the command as an array.
    When I run `wp move pull @remote --db --dry-run=1 --dry-run=1` from 'local'
    Then STDOUT should contain:
      """
      Success: Dry run complete, nothing was changed.
      """

    When I run `wp move push @remote --dry-run` from 'local'
    Then STDOUT should match /^Dry run: nothing is changed, the commands that would run are listed\./
    And STDOUT should contain:
      """
      wp search-replace 'https://example.com' 'https://remote.example.com' --all-tables-with-prefix --format=count
      """
    And STDOUT should contain:
      """
      wp @remote db import
      """
    And STDOUT should contain:
      """
      rsync
      """
    And STDOUT should contain:
      """
      Success: Dry run complete, nothing was changed.
      """

    When I run `wp option get move_test_value` from 'local'
    Then STDOUT should be:
      """
      local-value
      """

    When I run `wp option get move_test_value --path=remote`
    Then STDOUT should be:
      """
      remote-value
      """

    When I run `wp option get home` from 'local'
    Then STDOUT should be:
      """
      https://example.com
      """

    When I run `wp option get home --path=remote`
    Then STDOUT should be:
      """
      https://remote.example.com
      """
    And the local/wp-content/uploads/2026/01/from-remote.txt file should not exist
    And the local/wp-content/uploads/2026/01/from-local.txt file should exist
    And the remote/wp-content/uploads/2026/01/from-local.txt file should not exist
    And the remote/wp-content/uploads/2026/01/from-remote.txt file should exist
    And the local/.wp-move directory should not exist
