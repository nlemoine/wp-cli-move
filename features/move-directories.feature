@require-bin-rsync
Feature: Pull and push content directories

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

  Scenario: Mirror the uploads with a pull, then with a push
    Given a remote/wp-content/uploads/2026/01/from-remote.txt file:
      """
      remote file
      """
    And a local/wp-content/uploads/2026/01/only-local.txt file:
      """
      local file
      """

    When I run `wp move pull @remote --uploads` from 'local'
    Then STDOUT should contain:
      """
      Success: Pulled uploads from @remote in
      """
    And STDOUT should match /^ +\d+ files? transferred/m
    And the local/wp-content/uploads/2026/01/from-remote.txt file should be:
      """
      remote file
      """
    And the local/wp-content/uploads/2026/01/only-local.txt file should not exist
    And the remote/wp-content/uploads/2026/01/from-remote.txt file should exist
    And the local/.wp-move directory should not exist

    Given a local/wp-content/uploads/2026/02/from-local.txt file:
      """
      local file
      """
    And a remote/wp-content/uploads/2026/02/only-remote.txt file:
      """
      remote file
      """

    When I run `wp move push @remote --uploads --yes` from 'local'
    Then STDOUT should contain:
      """
      Success: Pushed uploads to @remote in
      """
    And the remote/wp-content/uploads/2026/02/from-local.txt file should be:
      """
      local file
      """
    And the remote/wp-content/uploads/2026/02/only-remote.txt file should not exist
    And the local/wp-content/uploads/2026/02/from-local.txt file should exist

  Scenario: Mirror the plugins without the files of a development checkout
    Given a remote/wp-content/plugins/move-test/move-test.php file:
      """
      <?php
      /**
       * Plugin Name: Move Test
       */
      """
    And a remote/wp-content/plugins/move-test/.git/HEAD file:
      """
      ref: refs/heads/main
      """
    And a remote/wp-content/plugins/move-test/node_modules/dependency/index.js file:
      """
      module.exports = {};
      """
    And a local/wp-content/plugins/only-local/only-local.php file:
      """
      <?php
      /**
       * Plugin Name: Only Local
       */
      """

    When I run `wp move pull @remote --plugins` from 'local'
    Then STDOUT should contain:
      """
      Success: Pulled plugins from @remote in
      """
    And the local/wp-content/plugins/move-test/move-test.php file should exist
    And the local/wp-content/plugins/move-test/.git directory should not exist
    And the local/wp-content/plugins/move-test/node_modules directory should not exist
    And the local/wp-content/plugins/only-local directory should not exist
    And the remote/wp-content/plugins/move-test/.git/HEAD file should exist

  Scenario: Copy a plugin linked from outside the plugins directory
    Given a checkout/linked-plugin/linked-plugin.php file:
      """
      <?php
      /**
       * Plugin Name: Linked Plugin
       */
      """
    And I run `ln -s {RUN_DIR}/checkout/linked-plugin remote/wp-content/plugins/linked-plugin`

    When I run `wp move pull @remote --plugins` from 'local'
    Then STDOUT should contain:
      """
      Success: Pulled plugins from @remote in
      """

    # Without the checkout, a link would dangle: the files must have been copied.
    When I run `rm -rf checkout`
    Then the local/wp-content/plugins/linked-plugin/linked-plugin.php file should exist
    And the local/wp-content/plugins/linked-plugin directory should exist

  Scenario: Sync the database and the uploads without a content flag
    Given I run `wp option add move_test_value remote-value --path=remote`
    And a remote/wp-content/uploads/2026/01/from-remote.txt file:
      """
      remote file
      """

    When I run `wp move pull @remote` from 'local'
    Then STDOUT should contain:
      """
      Success: Pulled database and uploads from @remote in
      """
    And the local/wp-content/uploads/2026/01/from-remote.txt file should exist

    When I run `wp option get move_test_value` from 'local'
    Then STDOUT should be:
      """
      remote-value
      """
