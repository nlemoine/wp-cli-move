<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Process\ProcessListener;

/**
 * Records what a running process printed and how many ticks it got
 */
final class RecordingProcessListener implements ProcessListener {

	/**
	 * @var list<string>
	 */
	public array $outputs = [];

	public int $ticks = 0;

	public function on_output( string $output ): void {
		$this->outputs[] = $output;
	}

	public function on_tick(): void {
		++$this->ticks;
	}

	/**
	 * Every chunk received, joined
	 */
	public function output(): string {
		return implode( '', $this->outputs );
	}
}
