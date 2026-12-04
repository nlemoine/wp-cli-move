<?php

namespace n5s\WpCliMove\WpCli;

/**
 * The flags of a command WP-CLI generated for a docker scheme
 *
 * `Runner::generate_ssh_command()` picks the TTY and stdin flags from the
 * terminal state of the running process: from a terminal, `docker exec` gets
 * `-t` and no `-i`, so a stream piped into it is not read, and the compose
 * schemes get a TTY, which corrupts a binary stream.
 */
final class DockerCommand {

	/**
	 * Make a generated command read the stream piped into it, without a TTY
	 *
	 * `docker exec` gets `-i` and no `-t`; `docker compose exec` and
	 * `docker compose run` (or `docker-compose`) get `-T`, their stdin is
	 * attached by default. The flags WP-CLI computes sit right before the
	 * container (2.12 and 3.x), after the environment flags of a `run` on 3.x.
	 * A command of any other shape is returned as it is.
	 *
	 * @param string $generated The command line WP-CLI generated.
	 * @param string $scheme The scheme of the alias.
	 * @param string $host The container or service, as given to WP-CLI.
	 * @param string $command The shell command given to WP-CLI.
	 */
	public static function for_stream( string $generated, string $scheme, string $host, string $command ): string {
		$container = escapeshellarg( $host );

		if ( 'docker' === $scheme ) {
			$head = self::head( $generated, '/^docker exec /', $container . ' sh -c ' . escapeshellarg( $command ) );

			return null !== $head
				? (string) preg_replace( '/(?:-t  )?(?:-i )?$/', '-i ', $head, 1 ) . substr( $generated, strlen( $head ) )
				: $generated;
		}

		if ( 'docker-compose' === $scheme ) {
			$head = self::head( $generated, '/^(?:docker compose|docker-compose) exec /', $container . ' sh -c ' . escapeshellarg( $command ) );

			return null !== $head
				? (string) preg_replace( '/(?:-T )?$/', '-T ', $head, 1 ) . substr( $generated, strlen( $head ) )
				: $generated;
		}

		if ( 'docker-compose-run' === $scheme ) {
			// WP-CLI passes the command of a `run` unescaped.
			$head = self::head( $generated, '/^(?:docker compose|docker-compose) run /', $container . ' ' . $command );

			return null !== $head
				? (string) preg_replace( '/(?:-T )?((?:-i )?(?:-e \S+ )*)$/', '-T $1', $head, 1 ) . substr( $generated, strlen( $head ) )
				: $generated;
		}

		return $generated;
	}

	/**
	 * What precedes the container in a generated command
	 *
	 * @param string $generated
	 * @param string $start Pattern the command must start with.
	 * @param string $tail What the command must end with: the container and the command.
	 * @return string|null Null when the command does not have that shape.
	 */
	private static function head( string $generated, string $start, string $tail ): ?string {
		if ( 1 !== preg_match( $start, $generated ) || ! str_ends_with( $generated, ' ' . $tail ) ) {
			return null;
		}

		return substr( $generated, 0, -strlen( $tail ) );
	}
}
