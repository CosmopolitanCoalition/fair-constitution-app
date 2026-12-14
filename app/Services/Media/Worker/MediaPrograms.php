<?php

namespace App\Services\Media\Worker;

/**
 * Lane media-worker (W-0633). Are the outside programs the job kinds need present on this box?
 * The answer is asked of the runner, so a test with the fake runner decides it.
 */
class MediaPrograms
{
    public function __construct(private readonly MediaRunner $runner) {}

    /**
     * Every program any kind needs, with whether it is present and the kinds that need it.
     *
     * @return list<array{program: string, present: bool, needed_by: list<string>}>
     */
    public function check(): array
    {
        $needed = [];
        foreach (MediaJobKinds::listing() as $kind) {
            foreach ($kind['programs'] as $program) {
                $needed[$program][] = $kind['label'];
            }
        }
        ksort($needed);
        $out = [];
        foreach ($needed as $program => $labels) {
            $out[] = ['program' => (string) $program, 'present' => $this->runner->has((string) $program), 'needed_by' => array_values(array_unique($labels))];
        }

        return $out;
    }

    /**
     * The programs one kind needs that are not on this box.
     *
     * @return list<string>
     */
    public function missingFor(MediaJobKind $kind): array
    {
        return array_values(array_filter($kind->programs(), fn ($p) => ! $this->runner->has((string) $p)));
    }
}
