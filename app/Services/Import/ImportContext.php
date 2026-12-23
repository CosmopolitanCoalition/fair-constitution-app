<?php

namespace App\Services\Import;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Lane import-tools (W-0665). What one run of an import knows while it reads files: the person,
 * the run, whether it is a dry run, and the counts.
 *
 * item() is the one gate for every item: an item whose source key was brought in before is
 * skipped; in a dry run a new item is counted and nothing is written; otherwise the write runs and
 * its result is noted under the key.
 */
class ImportContext
{
    /** The most problems a run keeps to show at the end. */
    public const MAX_PROBLEMS = 20;

    public int $written = 0;

    public int $skipped = 0;

    public int $refused = 0;

    /** @var list<string> */
    public array $problems = [];

    /** Values a kind keeps between the files of one run, for example the ids of labels it made. */
    public array $memo = [];

    public function __construct(
        public readonly User $user,
        public readonly string $kind,
        public readonly ?string $runId,
        public readonly bool $dry,
        private readonly ImportLedger $ledger,
    ) {}

    public function userId(): string
    {
        return (string) $this->user->getKey();
    }

    /** True when an item of this key was brought in before for the person. */
    public function known(string $key, ?string $kind = null): bool
    {
        return $this->ledger->has($this->userId(), $kind ?? $this->kind, $key);
    }

    /** The id of the row an earlier item of this key wrote, or null. */
    public function itemOf(string $key, ?string $kind = null): ?string
    {
        return $this->ledger->itemOf($this->userId(), $kind ?? $this->kind, $key);
    }

    /** Notes a key under a kind of its own, for example a conversation that holds imported lines. */
    public function remember(string $key, ?string $itemId, ?string $itemRef = null, ?string $kind = null): void
    {
        if (! $this->dry) {
            $this->ledger->remember($this->userId(), $kind ?? $this->kind, $key, $itemId, $itemRef, $this->runId);
        }
    }

    /**
     * One item. $write saves it and returns ['id' => ?string, 'ref' => ?string], or one plain
     * sentence when the store refused it. Returns written, skipped, refused or would (dry run).
     *
     * @param  callable(): (array{id?: ?string, ref?: ?string}|string)  $write
     */
    public function item(string $key, string $label, callable $write): string
    {
        if ($this->known($key)) {
            $this->skipped++;

            return 'skipped';
        }
        if ($this->dry) {
            $this->written++;

            return 'would';
        }
        try {
            // The item and its source key are saved together, so a stop between them cannot bring the item in twice.
            $out = DB::transaction(function () use ($write, $key) {
                $out = $write();
                if (is_array($out)) {
                    $this->ledger->remember($this->userId(), $this->kind, $key, $out['id'] ?? null, $out['ref'] ?? null, $this->runId);
                }

                return $out;
            });
        } catch (\Throwable $e) {
            $out = __('It could not be saved: :error', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }
        if (is_string($out)) {
            $this->refuse($label.': '.$out);

            return 'refused';
        }
        $this->written++;

        return 'written';
    }

    /** Counts one item that could not be read or saved, with the reason. */
    public function refuse(string $problem): void
    {
        $this->refused++;
        $this->problem($problem);
    }

    /** Keeps one plain sentence for the report, up to the bound. */
    public function problem(string $problem): void
    {
        if (count($this->problems) < self::MAX_PROBLEMS) {
            $this->problems[] = mb_substr($problem, 0, 300);
        }
    }
}
