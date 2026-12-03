<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\WpCli\DockerCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Flags of the docker commands a stream is piped into, on the command lines
 * `Runner::generate_ssh_command()` of WP-CLI 2.12 and 3.x generates for each
 * terminal state.
 */
final class DockerCommandTest extends TestCase {

	private const COMMAND = "gzip -d > '/var/www/html/dump-0123abc.sql'";

	private const ESCAPED = "'gzip -d > '\\''/var/www/html/dump-0123abc.sql'\\'''";

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function generated_commands(): array {
		$workdir = "--workdir '/var/www/html' ";
		$exec    = "'web' sh -c " . self::ESCAPED;
		$run     = "'web' " . self::COMMAND;

		return [
			// docker: `-t` when stdout is a terminal, `-i` when stdin is not.
			'docker, terminal'                         => [ 'docker', "docker exec {$workdir}-t  {$exec}", "docker exec {$workdir}-i {$exec}" ],
			'docker, stdin piped'                      => [ 'docker', "docker exec {$workdir}-t  -i {$exec}", "docker exec {$workdir}-i {$exec}" ],
			'docker, no terminal'                      => [ 'docker', "docker exec {$workdir}-i {$exec}", "docker exec {$workdir}-i {$exec}" ],
			'docker, stdout piped'                     => [ 'docker', "docker exec {$workdir}{$exec}", "docker exec {$workdir}-i {$exec}" ],
			'docker, user and ssh-args (3.x)'          => [ 'docker', "docker exec '-e' 'A=1' --user 'www-data' {$workdir}-t  {$exec}", "docker exec '-e' 'A=1' --user 'www-data' {$workdir}-i {$exec}" ],
			// docker-compose: `-T` unless stdout is a terminal.
			'docker compose exec, terminal'            => [ 'docker-compose', "docker compose exec {$workdir}{$exec}", "docker compose exec {$workdir}-T {$exec}" ],
			'docker compose exec, no terminal'         => [ 'docker-compose', "docker compose exec {$workdir}-T {$exec}", "docker compose exec {$workdir}-T {$exec}" ],
			'docker-compose exec, terminal'            => [ 'docker-compose', "docker-compose exec --user 'www-data' {$workdir}{$exec}", "docker-compose exec --user 'www-data' {$workdir}-T {$exec}" ],
			'docker compose exec, ssh-args (3.x)'      => [ 'docker-compose', "docker compose exec '-e' 'A=1' {$workdir}{$exec}", "docker compose exec '-e' 'A=1' {$workdir}-T {$exec}" ],
			// docker-compose-run: `-T` unless stdout is a terminal, `-i` when stdin is not.
			'docker compose run, terminal (2.12)'      => [ 'docker-compose-run', "docker compose run {$workdir}{$run}", "docker compose run {$workdir}-T {$run}" ],
			'docker compose run, stdin piped (2.12)'   => [ 'docker-compose-run', "docker compose run {$workdir}-i {$run}", "docker compose run {$workdir}-T -i {$run}" ],
			'docker compose run, no terminal (2.12)'   => [ 'docker-compose-run', "docker compose run {$workdir}-T -i {$run}", "docker compose run {$workdir}-T -i {$run}" ],
			'docker compose run, terminal (3.x)'       => [ 'docker-compose-run', "docker compose run {$workdir}-e WP_CLI_SSH_RUN=1 {$run}", "docker compose run {$workdir}-T -e WP_CLI_SSH_RUN=1 {$run}" ],
			'docker compose run, stdin piped (3.x)'    => [ 'docker-compose-run', "docker-compose run {$workdir}-i -e WP_CLI_SSH_RUN=1 -e WP_CLI_STRICT_ARGS_MODE=1 {$run}", "docker-compose run {$workdir}-T -i -e WP_CLI_SSH_RUN=1 -e WP_CLI_STRICT_ARGS_MODE=1 {$run}" ],
			'docker compose run, no terminal (3.x)'    => [ 'docker-compose-run', "docker compose run {$workdir}-T -i -e WP_CLI_SSH_RUN=1 {$run}", "docker compose run {$workdir}-T -i -e WP_CLI_SSH_RUN=1 {$run}" ],
			// Anything else is left as it is.
			'vagrant'                                  => [ 'vagrant', 'vagrant ssh -c ' . self::ESCAPED . " 'default'", 'vagrant ssh -c ' . self::ESCAPED . " 'default'" ],
			'docker, another container'                => [ 'docker', "docker exec {$workdir}-t  'db' sh -c " . self::ESCAPED, "docker exec {$workdir}-t  'db' sh -c " . self::ESCAPED ],
			'docker, another binary'                   => [ 'docker', "podman exec {$workdir}-t  {$exec}", "podman exec {$workdir}-t  {$exec}" ],
			'docker compose exec, another sub-command' => [ 'docker-compose', "docker compose run {$workdir}{$exec}", "docker compose run {$workdir}{$exec}" ],
		];
	}

	/**
	 * @dataProvider generated_commands
	 */
	#[DataProvider( 'generated_commands' )]
	public function test_a_stream_is_read_without_a_tty( string $scheme, string $generated, string $expected ): void {
		$this->assertSame( $expected, DockerCommand::for_stream( $generated, $scheme, 'web', self::COMMAND ) );
	}
}
