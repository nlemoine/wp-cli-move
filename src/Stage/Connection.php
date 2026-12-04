<?php

namespace n5s\WpCliMove\Stage;

/**
 * How a stage is reached from the machine `wp move` runs on
 */
interface Connection {

	/**
	 * The command line that runs a shell command on the stage
	 *
	 * @param string $command
	 * @return string
	 */
	public function command( string $command ): string;

	/**
	 * Human readable address of a path of the stage
	 *
	 * @param string $path
	 * @return string
	 */
	public function address( string $path ): string;

	/**
	 * The shell suffix that stores the output of a command in a file of the stage
	 *
	 * @param string $path Absolute path on the stage.
	 * @param bool $compress Compress the stream while it travels only, the
	 *                       file is stored as the command wrote it.
	 * @return string
	 */
	public function write_to( string $path, bool $compress = false ): string;

	/**
	 * The transport for rsync's `--rsh`
	 *
	 * @return string|null Null when rsync needs none.
	 * @throws UnsupportedSchemeException When rsync cannot reach the stage.
	 */
	public function rsync_rsh(): ?string;

	/**
	 * A path of the stage as an rsync source or target
	 *
	 * @param string $path
	 * @return string
	 * @throws UnsupportedSchemeException When rsync cannot reach the stage.
	 */
	public function rsync_location( string $path ): string;
}
