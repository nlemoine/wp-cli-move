Feature: Run hooks around a pull or a push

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
      move:
        hooks:
          pull:
            after:
              - wp option update move_test_hook pulled
          push:
            after:
              - command: wp option update move_test_hook pushed
                where: remote
      """

  Scenario: Run the after hook of a pull, unless hooks are skipped
    When I run `wp move pull @remote --db` from 'local'
    Then STDOUT should contain:
      """
      Success: Pulled database from @remote in
      """

    When I run `wp option get move_test_hook` from 'local'
    Then STDOUT should be:
      """
      pulled
      """

    # The pull replaces the local database: the option is only there if the hook runs again.
    When I run `wp move pull @remote --db --skip-hooks` from 'local'
    And I try `wp option get move_test_hook` from 'local'
    Then the return code should be 1

  Scenario: Run the after hook of a push on the other install
    When I run `wp move push @remote --db --yes` from 'local'
    Then STDOUT should contain:
      """
      Success: Pushed database to @remote in
      """

    When I run `wp option get move_test_hook --path=remote`
    Then STDOUT should be:
      """
      pushed
      """

    When I try `wp option get move_test_hook` from 'local'
    Then the return code should be 1

  Scenario: Run a hook with a command substitution entirely on its stage
    Given a local/wp-cli.yml file:
      """
      "@remote":
        path: {RUN_DIR}/remote
      move:
        hooks:
          push:
            after:
              - command: wp option update move_test_hook "$(wp option get home)"
                where: remote
      """

    When I run `wp move push @remote --db --yes` from 'local'
    Then STDOUT should contain:
      """
      Success: Pushed database to @remote in
      """

    # Run on the local install, the substitution would read https://example.com.
    When I run `wp option get move_test_hook --path=remote`
    Then STDOUT should be:
      """
      https://remote.example.com
      """
