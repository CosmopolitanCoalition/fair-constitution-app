<?php

namespace App\Services\Admin\Lab;

/**
 * W-0553, W-0564 - the one way the change lab reaches host-admin/box_admin.py. Each method is one
 * fixed verb of that program with a fixed list of arguments. There is no method that takes command
 * text. Every answer is data from an outside program: HostBoxAdmin checks its shape, and the lab
 * reads only the keys named here. Tests bind a fake.
 */
interface BoxAdmin
{
    /**
     * Is there a working copy, a coding agent program and php on the box.
     *
     * @return array{ok: bool, tree: bool, base: ?string, agent: bool, agent_program: ?string, php: bool, error: ?string}
     */
    public function status(): array;

    /**
     * A fresh working copy at the live commit.
     *
     * @return array{ok: bool, base: ?string, error: ?string}
     */
    public function open(): array;

    /**
     * The whole change in the working copy, its files and the hash of the diff text.
     *
     * @return array{ok: bool, diff: string, files: list<string>, hash: ?string, error: ?string}
     */
    public function diff(): array;

    /**
     * Syntax checks of the changed files, then the named test files, in the working copy.
     *
     * @param  list<string>  $tests
     * @return array{ok: bool, checks: list<array{name: string, ok: ?bool, output: string}>, hash: ?string, error: ?string}
     */
    public function check(array $tests): array;

    /**
     * The coding agent works in the working copy on this request. It applies nothing.
     *
     * @return array{ok: bool, output: string, timed_out: bool, cut: bool, exit: ?int, reason: ?string, error: ?string}
     */
    public function agent(string $request, int $seconds, int $maxBytes): array;

    /**
     * The fixed deploy step for this exact diff: backup first, then the diff goes into the live tree.
     *
     * @return array{ok: bool, base: ?string, db_marker: ?array<string, mixed>, rollback: list<string>, output: string, error: ?string}
     */
    public function apply(string $proposalId, string $diff, string $hash): array;

    /**
     * Undoes the last applied change.
     *
     * @return array{ok: bool, base: ?string, output: string, error: ?string}
     */
    public function rollback(string $proposalId): array;
}
