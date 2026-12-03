<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Output\Reporter;
use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Sync\Content;
use n5s\WpCliMove\Sync\Transfer;

/**
 * Records what is reported, prints nothing
 *
 * Every report is also kept in one ordered list, each as `<kind> <text>`:
 * `step db push @prod`, `note ...`, `warning ...`, `command @local wp ...`.
 */
final class RecordingReporter implements Reporter {

	/**
	 * @var list<string>
	 */
	private array $events = [];

	/**
	 * @var list<array{Content, Transfer}>
	 */
	private array $steps = [];

	/**
	 * @var list<string>
	 */
	private array $notes = [];

	/**
	 * @var list<string>
	 */
	private array $warnings = [];

	public function step( Content $content, Transfer $transfer ): void {
		$this->steps[]  = [ $content, $transfer ];
		$this->events[] = "step {$content->value} {$transfer->direction->value} {$transfer->remote->stage->name}";
	}

	public function note( string $message ): void {
		$this->notes[]  = $message;
		$this->events[] = "note {$message}";
	}

	public function warning( string $message ): void {
		$this->warnings[] = $message;
		$this->events[]   = "warning {$message}";
	}

	public function command( Command $command, string $line ): void {
		$this->events[] = "command {$command->stage} {$line}";
	}

	/**
	 * @return list<array{Content, Transfer}>
	 */
	public function steps(): array {
		return $this->steps;
	}

	/**
	 * @return list<string>
	 */
	public function notes(): array {
		return $this->notes;
	}

	/**
	 * @return list<string>
	 */
	public function warnings(): array {
		return $this->warnings;
	}

	/**
	 * @return list<string>
	 */
	public function events(): array {
		return $this->events;
	}
}
