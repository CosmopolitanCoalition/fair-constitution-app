<?php

namespace App\Services\Media\Worker;

/**
 * Lane media-worker (W-0633). The one way the media worker runs an outside program, for example
 * ffmpeg, ffprobe or a speech-to-text program.
 *
 * Rules every implementation keeps:
 *   - The program and its arguments come as an array. No shell reads them, so a file name or a
 *     person's text is never read as a command.
 *   - The program starts in $folder. The caller passes a folder inside the owner's media folder.
 *   - The program is stopped after $seconds.
 *   - $keepGoing is asked about once a second while the program runs. When it answers false the
 *     program is stopped. The worker passes the worker switch here, so no program runs on once
 *     the operator switches the worker off.
 *
 * The real implementation is ProcessMediaRunner. Tests bind FakeMediaRunner, so no test starts a
 * real program.
 */
interface MediaRunner
{
    /**
     * @param  list<string>  $argv  the program and its arguments
     * @param  string  $folder  the folder the program starts in
     * @param  int  $seconds  the time limit
     * @param  (callable(): bool)|null  $keepGoing  false stops the program
     */
    public function run(array $argv, string $folder, int $seconds, ?callable $keepGoing = null): MediaRunResult;

    /** Is this program present on the box? $program is a bare name such as "ffmpeg". */
    public function has(string $program): bool;
}
