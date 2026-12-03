<?php

namespace n5s\WpCliMove\Tests;

use Closure;
use n5s\WpCliMove\Output\Reporter;
use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\ProcessResult;
use n5s\WpCliMove\Stage\Stage;

/**
 * Records what is reported, prints nothing
 *
 * Every report is also kept in one ordered list, each as `<kind> <text>`:
 * `step @local Import database`, `note ...`, `warning ...`,
 * `command @local wp ...`. A step is recorded when it starts.
 */
final class RecordingReporter implements Reporter {

	/**
	 * @var list<string>
	 */
	private array $events = [];

	/**
	 * @var list<string>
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

	public function step( Stage $stage, string $title, Closure $callback ): mixed {
		$this->steps[]  = "{$stage->name} {$title}";
		$this->events[] = "step {$stage->name} {$title}";

		return $callback();
	}

	public function note( string $message ): void {
		$this->notes[]  = $message;
		$this->events[] = "note {$message}";
	}

	public function warning( string $message ): void {
		$this->warnings[] = $message;
		$this->events[]   = "warning {$message}";
	}

	public function command( Command $command, ProcessResult $result ): void {
		$this->events[] = "command {$command->stage} {$result->command}";
	}

	/**
	 * The steps, each as `<stage name> <title>`
	 *
	 * @return list<string>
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
