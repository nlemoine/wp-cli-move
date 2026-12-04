<?php

namespace n5s\WpCliMove\Sync;

use n5s\WpCliMove\Stage\Installation;

/**
 * The two installs of a sync, and which way it goes
 */
final readonly class Transfer {

	/**
	 * @param Direction $direction
	 * @param Installation $local The install `wp move` runs in.
	 * @param Installation $remote The alias it syncs with.
	 */
	public function __construct(
		public Direction $direction,
		public Installation $local,
		public Installation $remote,
	) {
	}

	/**
	 * Where the data is read
	 */
	public function source(): Installation {
		return Direction::Pull === $this->direction ? $this->remote : $this->local;
	}

	/**
	 * Where the data is written
	 */
	public function destination(): Installation {
		return Direction::Pull === $this->direction ? $this->local : $this->remote;
	}
}
