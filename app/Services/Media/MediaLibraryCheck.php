<?php

namespace App\Services\Media;

use App\Support\MediaMeta;

/**
 * MediaLibraryCheck (W-0448): reports which films and tracks are on the box.
 *
 * report() is the quick check. It reads the file list from the catalog (the
 * same list a download plans), looks at each file on disk and compares its
 * size with the integrity record. It names, per film, the master's state and
 * every audio and caption track that is missing or damaged. It reads no file
 * content, so it is fast enough for a page.
 *
 * deep() is the full check. It reads every present file and compares its
 * SHA-256 with the record. One file is one unit: each result is committed
 * before the next file starts, a stop costs one file, and a later run skips
 * the files it already checked.
 */
class MediaLibraryCheck
{
    public function __construct(
        private readonly MediaLibraryService $library,
        private readonly MediaFileLedger $ledger,
    ) {}

    /**
     * The quick check.
     *
     * @param  list<string>|null  $subjects  only these subject folders (all when null)
     * @return array{recorded: bool, films: list<array<string, mixed>>, totals: array<string, int>}
     */
    public function report(?array $subjects = null): array
    {
        $map = $this->ledger->map();

        $titles = [];
        foreach (MediaMeta::catalog() as $video) {
            $titles[(string) ($video['subject'] ?? '')] = [
                'id'    => (string) ($video['id'] ?? ''),
                'title' => (string) ($video['title'] ?? $video['subject'] ?? ''),
            ];
        }

        $films = [];
        $order = [];
        foreach ($this->library->planItems($subjects) as $item) {
            $subject = $item['subject'];
            if (! isset($films[$subject])) {
                $order[] = $subject;
                $films[$subject] = [
                    'id'       => $titles[$subject]['id'] ?? '',
                    'subject'  => $subject,
                    'title'    => $titles[$subject]['title'] ?? $subject,
                    'master'   => 'missing',
                    'audio'    => ['expected' => 0, 'present' => 0, 'missing' => [], 'damaged' => []],
                    'captions' => ['expected' => 0, 'present' => 0, 'missing' => [], 'damaged' => []],
                    'complete' => false,
                ];
            }

            $state = $this->library->fileState($item['dest'], $map);

            if ($item['kind'] === 'master') {
                $films[$subject]['master'] = $state;

                continue;
            }

            $kind = $item['kind'] === 'audio' ? 'audio' : 'captions';
            $name = (string) ($item['track_name'] ?? '');
            $films[$subject][$kind]['expected']++;
            if ($state === 'present') {
                $films[$subject][$kind]['present']++;
            } elseif ($state === 'missing') {
                $films[$subject][$kind]['missing'][] = $name;
            } else {
                $films[$subject][$kind]['damaged'][] = $name;
            }
        }

        $totals = [
            'films'           => 0,
            'films_complete'  => 0,
            'masters_present' => 0,
            'files_expected'  => 0,
            'files_present'   => 0,
            'files_missing'   => 0,
            'files_damaged'   => 0,
        ];

        $out = [];
        foreach ($order as $subject) {
            $film = $films[$subject];

            $expected = 1 + $film['audio']['expected'] + $film['captions']['expected'];
            $present = ($film['master'] === 'present' ? 1 : 0) + $film['audio']['present'] + $film['captions']['present'];
            $missing = ($film['master'] === 'missing' ? 1 : 0) + count($film['audio']['missing']) + count($film['captions']['missing']);

            $film['complete'] = $present === $expected;
            $out[] = $film;

            $totals['films']++;
            $totals['films_complete'] += $film['complete'] ? 1 : 0;
            $totals['masters_present'] += $film['master'] === 'present' ? 1 : 0;
            $totals['files_expected'] += $expected;
            $totals['files_present'] += $present;
            $totals['files_missing'] += $missing;
            $totals['files_damaged'] += $expected - $present - $missing;
        }

        return [
            // False before the integrity record exists: sizes are not compared.
            'recorded' => $this->ledger->ready(),
            'films'    => $out,
            'totals'   => $totals,
        ];
    }

    /**
     * The files the full check will read, with their sizes, largest and
     * smallest in turn. A file that is not on disk is left out. A file checked
     * after its last change is left out unless $force is true.
     *
     * @param  list<string>|null  $subjects
     * @return list<array{subject: string, kind: string, track_name: string|null, dest: string, bytes: int}>
     */
    public function deepPlan(?array $subjects = null, bool $force = false): array
    {
        $map = $this->ledger->map();
        $todo = [];

        foreach ($this->library->planItems($subjects) as $item) {
            $abs = $this->library->destAbs($item['dest']);
            if (! is_file($abs)) {
                continue;
            }
            $bytes = (int) @filesize($abs);
            if ($bytes <= 0) {
                continue;
            }

            $row = $map[$this->ledger->key($item['dest'])] ?? null;
            if (! $force && $row !== null && $row->sha256 !== null && $row->verified_at !== null
                && (string) $row->state === 'sound'
                && (int) @filemtime($abs) <= (int) strtotime((string) $row->verified_at)
                && (int) $row->bytes === $bytes) {
                continue;
            }

            $todo[] = [
                'subject'    => $item['subject'],
                'kind'       => $item['kind'],
                'track_name' => $item['track_name'],
                'dest'       => $item['dest'],
                'bytes'      => $bytes,
            ];
        }

        usort($todo, static fn (array $a, array $b): int => [$b['bytes'], $a['dest']] <=> [$a['bytes'], $b['dest']]);

        // Largest, smallest, next largest, next smallest: a problem in either
        // size class shows early.
        $out = [];
        $lo = 0;
        $hi = count($todo) - 1;
        $takeLow = true;
        while ($lo <= $hi) {
            $out[] = $takeLow ? $todo[$lo++] : $todo[$hi--];
            $takeLow = ! $takeLow;
        }

        return $out;
    }

    /**
     * The full check of one file. Returns `sound`, `recorded` (the file had no
     * record and now has one) or `bad` (the SHA-256 differs from the record or
     * from the source list: the row is marked and the next run fetches the
     * file again). The result is committed before this returns.
     */
    public function deepOne(string $dest): string
    {
        $abs = $this->library->destAbs($dest);
        $sha = is_file($abs) ? hash_file('sha256', $abs) : false;
        if ($sha === false) {
            return 'missing';
        }
        $sha = strtolower($sha);
        $bytes = (int) @filesize($abs);

        $row = $this->ledger->find($dest);

        $recorded = $row !== null && is_string($row->sha256) && $row->sha256 !== '' ? strtolower($row->sha256) : null;
        $promised = $row !== null && is_string($row->expected_sha256) && $row->expected_sha256 !== ''
            ? strtolower($row->expected_sha256)
            : null;

        // The source list is the stronger witness; the box's own record is next.
        $want = $promised ?? $recorded;
        if ($want !== null && ! hash_equals($want, $sha)) {
            $this->ledger->markBad($dest);

            return 'bad';
        }

        $this->ledger->record($dest, $bytes, $sha, landed: false);

        return $want === null ? 'recorded' : 'sound';
    }

    /**
     * The source file list of this library, from the integrity record: every
     * catalog file that is present and has a recorded SHA-256. This is the
     * shape MediaPullPlanner::manifest() reads.
     *
     * @return array{files: array<string, array{bytes: int, sha256: string}>}
     */
    public function manifest(): array
    {
        $map = $this->ledger->map();
        $files = [];

        foreach ($this->library->planItems(null) as $item) {
            $row = $map[$this->ledger->key($item['dest'])] ?? null;
            if ($row === null || $row->sha256 === null || $row->bytes === null) {
                continue;
            }
            if ($this->library->fileState($item['dest'], $map) !== 'present') {
                continue;
            }
            $files[$item['source_path']] = ['bytes' => (int) $row->bytes, 'sha256' => (string) $row->sha256];
        }

        return ['files' => $files];
    }
}
