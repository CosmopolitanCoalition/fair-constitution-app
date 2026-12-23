<?php

namespace App\Services\Media\Worker;

/**
 * Lane media-worker (W-0633). A runner for tests. It starts no program.
 *
 * A test binds it in place of the real runner:
 *
 *   $fake = new FakeMediaRunner;
 *   $fake->respond('ffprobe', fn (array $argv, string $folder) => new MediaRunResult(0, "12.5\n"));
 *   app()->instance(MediaRunner::class, $fake);
 *
 * With no answer set for a program, a run ends with exit code 0 and no output. Every call is kept
 * in $calls. A program named in missing() is reported as absent and does not start.
 * Before it answers, the fake asks $keepGoing once, as the real runner does while a program runs.
 * When that answers false the run is reported as stopped.
 */
class FakeMediaRunner implements MediaRunner
{
    /** @var list<array{argv: list<string>, folder: string, seconds: int}> */
    public array $calls = [];

    /** @var array<string, callable> */
    private array $answers = [];

    /** @var list<string> */
    private array $absent = [];

    /** Sets the answer for one program. The callable gets the argv and the folder and returns a MediaRunResult. */
    public function respond(string $program, callable $answer): static
    {
        $this->answers[$program] = $answer;

        return $this;
    }

    /** Marks programs as absent from the box. */
    public function missing(string ...$programs): static
    {
        $this->absent = array_values(array_unique(array_merge($this->absent, $programs)));

        return $this;
    }

    public function run(array $argv, string $folder, int $seconds, ?callable $keepGoing = null): MediaRunResult
    {
        $argv = array_values(array_map('strval', $argv));
        $this->calls[] = ['argv' => $argv, 'folder' => $folder, 'seconds' => $seconds];
        $program = $argv[0] ?? '';
        if ($program === '' || ! $this->has($program)) {
            return new MediaRunResult(null, '', __('The program was not found on this box.'), started: false);
        }
        if ($keepGoing !== null && ! $keepGoing()) {
            return new MediaRunResult(null, '', '', stopped: true);
        }
        $answer = $this->answers[$program] ?? null;

        return $answer === null ? new MediaRunResult(0) : $answer($argv, $folder);
    }

    public function has(string $program): bool
    {
        return ! in_array($program, $this->absent, true);
    }

    /** The calls of one program. */
    public function callsOf(string $program): array
    {
        return array_values(array_filter($this->calls, fn ($c) => ($c['argv'][0] ?? '') === $program));
    }
}
