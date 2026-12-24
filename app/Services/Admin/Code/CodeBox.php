<?php

namespace App\Services\Admin\Code;

/**
 * W-1111 - the one way the code changes of several agents reach host-admin/box_admin.py. Each method
 * is one fixed work verb of that program for the working copy of one change request. There is no
 * method that takes command text. Every answer is data from an outside program: HostCodeBox checks
 * its shape. Tests bind a fake.
 */
interface CodeBox
{
    /**
     * Is there a coding agent program and php on the box, does an agent run in a contained place, and
     * may one run at all (runs): a box that cannot close the agent in runs none, until its owner allows it at the box.
     *
     * @return array{ok: bool, agent: bool, agent_program: ?string, php: bool, contained: bool, runs: bool, base: ?string, error: ?string}
     */
    public function status(): array;

    /**
     * A fresh working copy of this change request at the live commit, on its own branch. With a diff
     * (a change that a linked box offered) the diff is put into the fresh working copy.
     *
     * @return array{ok: bool, base: ?string, error: ?string}
     */
    public function open(string $changeId, string $branch, ?string $diff = null): array;

    /**
     * The whole change in that working copy, its files and the hash of the diff text.
     *
     * @return array{ok: bool, diff: string, files: list<string>, hash: ?string, error: ?string}
     */
    public function diff(string $changeId): array;

    /**
     * Syntax checks of the changed files, then the named test files, in that working copy.
     *
     * @param  list<string>  $tests
     * @return array{ok: bool, checks: list<array{name: string, ok: ?bool, output: string}>, hash: ?string, error: ?string}
     */
    public function check(string $changeId, array $tests): array;

    /**
     * The coding agent works in that working copy on this request. With $review it only reads: what
     * it edits is put back. It applies nothing.
     *
     * @return array{ok: bool, output: string, timed_out: bool, cut: bool, exit: ?int, contained: bool, reason: ?string, error: ?string}
     */
    public function agent(string $changeId, string $request, int $seconds, int $maxBytes, bool $review = false): array;

    /**
     * The last lines the agent of this change request printed so far.
     *
     * @return array{ok: bool, text: string, quiet_seconds: ?int}
     */
    public function progress(string $changeId): array;

    /** Ends the agent run of this change request now. It never waits for the run. */
    public function stop(string $changeId): void;

    /**
     * The fixed deploy step for this exact diff: backup first, then the diff goes into the live tree.
     *
     * @return array{ok: bool, base: ?string, db_marker: ?array<string, mixed>, rollback: list<string>, output: string, error: ?string, busy?: bool}
     */
    public function join(string $changeId, string $diff, string $hash): array;

    /**
     * Undoes the change that joined last.
     *
     * @return array{ok: bool, base: ?string, output: string, error: ?string}
     */
    public function rollback(string $changeId): array;

    /** Removes the working copy of this change request and its branch. The live code is not touched. */
    public function close(string $changeId): void;
}
