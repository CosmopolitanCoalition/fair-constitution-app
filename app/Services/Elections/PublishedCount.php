<?php

namespace App\Services\Elections;

use App\Domain\Counting\BallotSet;
use App\Domain\Counting\CountInput;
use App\Domain\Counting\CountResult;
use App\Jobs\PublishBallotHashesJob;
use App\Models\Ballot;
use App\Models\Tabulation;
use App\Services\VoteCountingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * W-0760: the published record of a count, from which a third party recounts the race.
 *
 * THE RECORD holds each distinct ranking with the number of ballots that carry it, the people who
 * were counted, the seats, the method, the tie seed, and the sorted fingerprints of the ballots. It
 * holds no voter, no time, no salt and no link between a fingerprint and a ranking.
 *
 * THE RECOUNT (recount()) reads that record alone. It uses no database and no key. It checks the
 * hash of the rankings, the number of ballots and the tie seed, then runs the public counting
 * method. The result must give the certified record hash.
 *
 * WHAT IT DOES NOT PROVE, for the reviewer of the ballot scheme: that the published rankings are the
 * sealed ballots. The box that holds the key opens the ballots and publishes the groups. A proof of
 * that step needs a verifiable shuffle.
 *
 * The parts are bounded (LINES_PER_PART), so a large race is written and sent in steps.
 */
class PublishedCount
{
    public const FORMAT = 'cga-count-record/1';

    private const LINES_PER_PART = 1000;

    /**
     * Writes the grouped rankings of one finished count. The caller runs it inside the step that
     * completes the count. Returns the hash of the rankings, for the audit entry.
     */
    public function publish(Tabulation $tabulation, CountInput $input, CountResult $result): string
    {
        $hash = hash_init('sha256');
        $groups = 0;
        $part = 0;
        $lines = [];
        $write = function () use (&$lines, &$part, $tabulation): void {
            if ($lines === []) {
                return;
            }
            DB::table('published_rankings')->insert(['id' => (string) Str::uuid(), 'tabulation_id' => $tabulation->id,
                'part_no' => ++$part, 'lines' => implode("\n", $lines), 'created_at' => now()]);
            $lines = [];
        };
        foreach ($input->ballots->groups() as $group) {
            $lines[] = $line = $group['count'].' '.implode('>', $group['ranking']);
            hash_update($hash, $line."\n");
            $groups++;
            if (count($lines) >= self::LINES_PER_PART) {
                $write();
            }
        }
        $write();
        $rankingsHash = hash_final($hash);
        $tabulation->forceFill(['ballot_record' => [
            'method' => $result->kind,
            'candidacy_ids' => array_values($input->candidacyIds),
            'excluded' => array_values($input->excluded),
            'tie_seed' => $input->tieSeedBase,
            'ballots' => count($input->ballots),
            'groups' => $groups,
            'rankings_hash' => $rankingsHash,
        ]])->save();

        return $rankingsHash;
    }

    /** True when this count has a published record. A count of an earlier version has none. */
    public static function has(?Tabulation $tabulation): bool
    {
        return $tabulation !== null && is_array($tabulation->ballot_record) && Schema::hasTable('published_rankings');
    }

    /**
     * The record as JSON text, in pieces, for a download. One part of the rankings is in memory at a time.
     *
     * @param  array<string, string>  $names  candidacy id => name
     * @return \Generator<int, string>
     */
    public function stream(Tabulation $tabulation, array $names = []): \Generator
    {
        $record = (array) $tabulation->ballot_record;
        $json = fn (mixed $v): string => (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $head = [
            'format' => self::FORMAT,
            'race_id' => (string) $tabulation->race_id,
            'count_id' => (string) $tabulation->id,
            'count_kind' => $tabulation->kind,
            'engine_version' => $tabulation->engine_version,
            'method' => $record['method'],
            'seats' => (int) $tabulation->seats,
            'candidacies' => array_map(fn ($id) => ['id' => $id, 'name' => $names[$id] ?? null], $record['candidacy_ids']),
            'excluded' => $record['excluded'],
            'tie_seed' => $record['tie_seed'],
            'ballots' => (int) $record['ballots'],
            'groups' => (int) $record['groups'],
            'rankings_hash' => $record['rankings_hash'],
            'result' => ['record_hash' => $tabulation->record_hash, 'quota' => (int) $tabulation->quota, 'total_valid' => (int) $tabulation->total_valid,
                'elected' => DB::table('race_results')->where('tabulation_id', $tabulation->id)->where('is_runner_up', false)
                    ->orderBy('round_elected')->orderBy('candidacy_id')->pluck('candidacy_id')->map(fn ($i) => (string) $i)->all()],
        ];
        yield substr($json($head), 0, -1).",\n\"rankings\":[";
        $comma = '';
        foreach (DB::table('published_rankings')->where('tabulation_id', $tabulation->id)->orderBy('part_no')->pluck('id') as $id) {
            $lines = explode("\n", (string) DB::table('published_rankings')->where('id', $id)->value('lines'));
            yield $comma.implode(",\n", array_map($json, $lines));
            $comma = ",\n";
        }
        yield "],\n\"ballot_hashes\":[";
        $comma = '';
        foreach (Ballot::query()->where('race_id', $tabulation->race_id)->where('kind', Ballot::KIND_RANKED)->orderBy('ballot_hash')->select('ballot_hash')->toBase()->cursor() as $row) {
            yield $comma.$json((string) $row->ballot_hash);
            $comma = ',';
        }
        yield "]}\n";
    }

    /**
     * Recounts a race from its published record alone. No database is read.
     *
     * @param  array<string, mixed>  $record  the decoded file
     *
     * @throws InvalidArgumentException when the record contradicts itself
     */
    public static function recount(array $record): CountResult
    {
        if (($record['format'] ?? null) !== self::FORMAT || ! is_array($record['rankings'] ?? null) || ! is_array($record['ballot_hashes'] ?? null)) {
            throw new InvalidArgumentException(__('This file is not a published count record.'));
        }
        $hash = hash_init('sha256');
        $total = 0;
        $groups = [];
        foreach ($record['rankings'] as $line) {
            if (! is_string($line) || ! preg_match('/^([1-9][0-9]*) (.+)$/', $line, $m)) {
                throw new InvalidArgumentException(__('A line of the rankings cannot be read.'));
            }
            hash_update($hash, $line."\n");
            $groups[] = [explode('>', $m[2]), (int) $m[1]];
            $total += (int) $m[1];
        }
        if (! hash_equals((string) ($record['rankings_hash'] ?? ''), hash_final($hash))) {
            throw new InvalidArgumentException(__('The rankings do not match their published hash.'));
        }
        if ($total !== (int) ($record['ballots'] ?? -1) || $total !== count($record['ballot_hashes'])) {
            throw new InvalidArgumentException(__('The number of ballots does not match the rankings and the fingerprints.'));
        }
        // The seed of a tie comes from the fingerprints, which were published before the count.
        $seed = hash('sha256', PublishBallotHashesJob::rootHash($record['ballot_hashes']).':'.($record['race_id'] ?? ''));
        if (! hash_equals($seed, (string) ($record['tie_seed'] ?? ''))) {
            throw new InvalidArgumentException(__('The tie seed does not come from the published fingerprints.'));
        }
        $input = new CountInput(array_column($record['candidacies'] ?? [], 'id'), (int) ($record['seats'] ?? 0), BallotSet::fromGrouped($groups),
            array_values($record['excluded'] ?? []), $seed);

        return ($record['method'] ?? '') === 'rcv' ? (new VoteCountingService)->countRcv($input) : (new VoteCountingService)->countStv($input);
    }
}
