<?php

namespace n5s\WpCliMove\Stage;

/**
 * {@see Connection::write_to()} for a stage reached through a command: the
 * stream is piped to a command run on the stage, which writes the file there
 */
trait PipesToCommand {

	abstract public function command( string $command ): string;

	public function write_to( string $path, bool $compress = false ): string {
		// Concatenated, never a sprintf() format: the command may contain `%`
		// (e.g. `-oControlPath=~/.ssh/cm-%r@%h:%p`).
		$suffix  = $compress ? ' | gzip -9' : '';
		$suffix .= ' | ' . $this->command( ( $compress ? 'gzip -d' : 'cat' ) . ' > ' . escapeshellarg( $path ) );

		return $suffix;
	}
}
