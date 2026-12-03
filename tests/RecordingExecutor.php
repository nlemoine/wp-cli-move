<?php

namespace n5s\WpCliMove\Tests;

use n5s\WpCliMove\Process\Command;
use n5s\WpCliMove\Process\CommandKind;
use n5s\WpCliMove\Process\Executor;
use n5s\WpCliMove\Process\ProcessFailedException;
use n5s\WpCliMove\Process\ProcessResult;

/**
 * Records the commands it is asked to run, runs none
 *
 * A command is answered by the first scripted rule matching it, otherwise it
 * succeeds with no output.
 */
final class RecordingExecutor implements Executor {

	/**
	 * @var list<Command>
	 */
	private array $commands = [];

	/**
	 * @var list<array{stage: string, needle: string, exit_code: int, stdout: string, stderr: string}>
	 */
	private array $rules = [];

	/**
	 * Answer the commands run on a stage whose line contains a string
	 */
	public function answer( string $stage, string $needle, string $stdout ): self {
		return $this->add_rule( $stage, $needle, 0, $stdout, '' );
	}

	/**
	 * Fail the commands run on a stage whose line contains a string
	 */
	public function fail( string $stage, string $needle, string $stderr = 'Error: it failed.', int $exit_code = 1 ): self {
		return $this->add_rule( $stage, $needle, $exit_code, '', $stderr );
	}

	public function run( Command $command ): ProcessResult {
		$this->commands[] = $command;

		$rule = [
			'exit_code' => 0,
			'stdout'    => '',
			'stderr'    => '',
		];
		foreach ( $this->rules as $candidate ) {
			if ( $candidate['stage'] === $command->stage && str_contains( $command->line, $candidate['needle'] ) ) {
				$rule = $candidate;
				break;
			}
		}

		$result = new ProcessResult(
			command: $this->describe( $command ),
			exit_code: $rule['exit_code'],
			stdout: $rule['stdout'],
			stderr: $rule['stderr'],
		);

		if ( ! $result->is_successful() ) {
			throw new ProcessFailedException( $result );
		}

		return $result;
	}

	public function describe( Command $command ): string {
		return ( CommandKind::Wp === $command->kind ? 'wp ' : '' ) . $command->line;
	}

	/**
	 * @return list<Command>
	 */
	public function commands(): array {
		return $this->commands;
	}

	/**
	 * The recorded commands, each as `<stage> <command line>`
	 *
	 * @return list<string>
	 */
	public function lines(): array {
		return array_map( fn( Command $command ): string => "{$command->stage} {$this->describe( $command )}", $this->commands );
	}

	private function add_rule( string $stage, string $needle, int $exit_code, string $stdout, string $stderr ): self {
		$this->rules[] = [
			'stage'     => $stage,
			'needle'    => $needle,
			'exit_code' => $exit_code,
			'stdout'    => $stdout,
			'stderr'    => $stderr,
		];

		return $this;
	}
}
