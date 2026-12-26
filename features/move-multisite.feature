Feature: Sync the database of a multisite

  Scenario: Pull a subdomain network whose site was created in http
    Given a WP installation in 'local'
    And I run `cp -R local remote`
    And I run `wp config set DB_NAME {DB_NAME}_scaffold --path=remote`
    And I run `wp db reset --yes --path=remote`
    # `try`: WP-CLI warns about the wildcard DNS of a subdomain network.
    And I try `wp core multisite-install --subdomains --url=https://remote.example.com --title=Remote --admin_user=admin --admin_password=password1 --admin_email=admin@example.com --skip-email --path=remote`
    And I try `wp core multisite-convert --subdomains --path=local`
    And a local/wp-cli.yml file:
      """
      "@remote":
        path: {RUN_DIR}/remote
      """
    And I run `wp site create --slug=en --path=remote`

    # WordPress gives an http URL to the site, on an https network.
    When I run `wp site list --field=url --path=remote`
    Then STDOUT should contain:
      """
      http://en.remote.example.com/
      """

    Given I run `wp option add move_test_links 'https://en.remote.example.com/a http://en.remote.example.com/b admin@remote.example.com' --path=remote`

    When I run `wp move pull @remote --db` from 'local'
    Then STDOUT should contain:
      """
      Success: Pulled database from @remote in
      """

    When I run `wp option get move_test_links` from 'local'
    Then STDOUT should be:
      """
      https://en.example.com/a https://en.example.com/b admin@remote.example.com
      """

    When I run `wp site list --field=url` from 'local'
    Then STDOUT should contain:
      """
      https://en.example.com/
      """
