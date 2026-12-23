<?php

namespace App\Services\Legislature;

use App\Domain\Forms\FormRegistry;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * W-0692 (lane minutes-rooms): a read-only check that every governance act of a legislature
 * session has a published record (Art. II section 2).
 *
 * How the range is read. The audit log is very large, so the check never scans it. It finds
 * the first and last audit entry of the session's time range by a binary search on the unique
 * seq index (about thirty single-row reads), then reads that seq range in bounded chunks,
 * filtered to the legislature's jurisdiction. A web request reads at most maxRows entries. The
 * command `legislature:check-records` runs the same check over many sessions.
 *
 * How an act is matched to its record. The engine writes an act's public records inside the
 * act's own transaction, before the act's own entry, while it holds the one audit append lock.
 * So the 'records/published' entries right before an act entry belong to that act. The check
 * then confirms each named record still exists in public_records.
 *
 * Some acts are carried by the session's published minutes instead of a record of their own:
 * calling the session, the agenda, attendance, motions and floor votes. Those count as
 * published when the session's minutes record exists.
 */
class RecordCompleteness
{
    /** Audit modules whose acts are governance acts of a legislature. */
    public const MODULES = ['legislature'];

    /** Forms whose acts the session's published minutes carry. */
    public const CARRIED_BY_MINUTES = ['F-SPK-001', 'F-SPK-002', 'F-LEG-002', 'F-LEG-004', 'F-LEG-007', 'F-SPK-004'];

    /** Seconds added on each side of the session's time range. Entry times are transaction start times. */
    private const EDGE_SECONDS = 120;

    /** The most entries one web request reads. */
    public const WEB_MAX_ROWS = 5000;

    /**
     * Check one session.
     *
     * @return array{session_id: string, from_seq: ?int, to_seq: ?int, read: int, acts: int,
     *     missing: list<array{seq: int, form: string, name: string, event: string, at: ?string}>,
     *     events: list<array{seq: int, form: string, name: string, event: string, at: ?string, published: bool, via: ?string}>,
     *     complete: bool, truncated: bool, next_seq: ?int, minutes_published: bool}
     */
    public function forSession(string $sessionId, int $maxRows = self::WEB_MAX_ROWS, ?int $startAfterSeq = null): array
    {
        $session = DB::table('legislature_sessions')->where('id', $sessionId)
            ->first(['id', 'legislature_id', 'status', 'scheduled_for', 'opened_at', 'adjourned_at', 'minutes_record_id']);
        if ($session === null) {
            throw new InvalidArgumentException(__('Unknown session.'));
        }
        // A box or fixture without the audit tables has nothing to compare. The check says so.
        if (! Schema::hasTable('audit_log') || ! Schema::hasTable('legislatures') || ! Schema::hasTable('public_records')) {
            return ['session_id' => (string) $session->id, 'from_seq' => null, 'to_seq' => null, 'read' => 0, 'acts' => 0,
                'missing' => [], 'events' => [], 'complete' => true, 'truncated' => false, 'next_seq' => null, 'minutes_published' => false, 'available' => false];
        }
        $jurisdictionId = DB::table('legislatures')->where('id', $session->legislature_id)->value('jurisdiction_id');

        $minutesPublished = $session->minutes_record_id !== null
            && DB::table('public_records')->where('id', $session->minutes_record_id)->exists();

        $result = [
            'session_id' => (string) $session->id,
            'from_seq' => null,
            'to_seq' => null,
            'read' => 0,
            'acts' => 0,
            'missing' => [],
            // Every governance act of the session in the audit log, each with how it is published.
            'events' => [],
            'complete' => true,
            'truncated' => false,
            'next_seq' => null,
            'minutes_published' => $minutesPublished,
            'available' => true,
        ];

        $start = $session->opened_at ?? $session->scheduled_for;
        if ($start === null || $jurisdictionId === null) {
            return $result;
        }
        $from = Carbon::parse($start)->subSeconds(self::EDGE_SECONDS);
        $to = Carbon::parse($session->adjourned_at ?? now())->addSeconds(self::EDGE_SECONDS);

        $fromSeq = $this->firstSeqAtOrAfter($from);
        $toSeq = $this->lastSeqAtOrBefore($to);
        if ($fromSeq === null || $toSeq === null || $toSeq < $fromSeq) {
            return $result;
        }
        $result['from_seq'] = $fromSeq;
        $result['to_seq'] = $toSeq;

        $cursor = max($fromSeq - 1, (int) ($startAfterSeq ?? 0));
        $chunk = $this->chunkSize();
        $pending = [];
        $acts = [];

        while ($cursor < $toSeq) {
            $limit = min($chunk, $maxRows - $result['read']);
            if ($limit <= 0) {
                $result['truncated'] = true;
                $result['next_seq'] = $cursor;
                break;
            }
            $rows = DB::table('audit_log')
                ->where('seq', '>', $cursor)->where('seq', '<=', $toSeq)
                ->where('jurisdiction_id', $jurisdictionId)
                ->orderBy('seq')->limit($limit)
                ->get(['seq', 'occurred_at', 'module', 'event', 'ref', 'payload', 'rejected']);
            if ($rows->isEmpty()) {
                break;
            }
            foreach ($rows as $row) {
                $cursor = (int) $row->seq;
                $result['read']++;
                $ref = (string) ($row->ref ?? '');
                $rejected = (bool) $row->rejected;
                $payload = is_string($row->payload) ? (json_decode($row->payload, true) ?: []) : (array) $row->payload;

                if ($row->module === 'records' && $row->event === 'published' && ! $rejected) {
                    if (isset($payload['record_id'])) {
                        $pending[] = (string) $payload['record_id'];
                    }

                    continue;
                }
                if (! str_starts_with($ref, 'F-')) {
                    continue;
                }
                // Any other filing closes the group of records before it.
                $own = $pending;
                $pending = [];
                if ($rejected || ! in_array($row->module, self::MODULES, true) || ! $this->belongsTo($payload, $session)) {
                    continue;
                }
                $acts[] = ['seq' => (int) $row->seq, 'form' => $ref, 'event' => (string) $row->event,
                    'at' => $row->occurred_at !== null ? Carbon::parse($row->occurred_at)->utc()->toIso8601String() : null, 'records' => $own];
            }
            if ($rows->count() < $limit) {
                break;
            }
        }

        $existing = $this->existingRecords(array_merge(...array_map(fn ($a) => $a['records'], $acts ?: [['records' => []]])));
        foreach ($acts as $act) {
            $result['acts']++;
            $hasOwn = array_intersect($act['records'], $existing) !== [];
            $carried = $minutesPublished && in_array($act['form'], self::CARRIED_BY_MINUTES, true);
            $row = [
                'seq' => $act['seq'],
                'form' => $act['form'],
                'name' => FormRegistry::exists($act['form']) ? FormRegistry::meta($act['form'])['name'] : $act['form'],
                'event' => $act['event'],
                'at' => $act['at'],
            ];
            $result['events'][] = $row + ['published' => $hasOwn || $carried, 'via' => $hasOwn ? 'record' : ($carried ? 'minutes' : null)];
            if (! $hasOwn && ! $carried) {
                $result['missing'][] = $row;
            }
        }
        $result['complete'] = $result['missing'] === [];

        return $result;
    }

    /** A filing for another session or another legislature is not this session's act. */
    private function belongsTo(array $payload, object $session): bool
    {
        if (isset($payload['session_id']) && (string) $payload['session_id'] !== (string) $session->id) {
            return false;
        }
        if (isset($payload['legislature_id']) && (string) $payload['legislature_id'] !== (string) $session->legislature_id) {
            return false;
        }

        return true;
    }

    /** @return list<string> the record ids of this list that exist in public_records */
    private function existingRecords(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::table('public_records')->whereIn('id', $chunk)->pluck('id') as $id) {
                $out[] = (string) $id;
            }
        }

        return $out;
    }

    /** The smallest seq whose entry time is at or after this moment. Binary search on the seq index. */
    public function firstSeqAtOrAfter(CarbonInterface $at): ?int
    {
        [$lo, $hi] = $this->bounds();
        $answer = null;
        while ($lo !== null && $lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            $row = DB::table('audit_log')->where('seq', '>=', $mid)->orderBy('seq')->first(['seq', 'occurred_at']);
            if ($row === null) {
                $hi = $mid - 1;

                continue;
            }
            if (Carbon::parse($row->occurred_at)->greaterThanOrEqualTo($at)) {
                $answer = (int) $row->seq;
                $hi = $mid - 1;
            } else {
                $lo = (int) $row->seq + 1;
            }
        }

        return $answer;
    }

    /** The largest seq whose entry time is at or before this moment. Binary search on the seq index. */
    public function lastSeqAtOrBefore(CarbonInterface $at): ?int
    {
        [$lo, $hi] = $this->bounds();
        $answer = null;
        while ($lo !== null && $lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            $row = DB::table('audit_log')->where('seq', '<=', $mid)->orderByDesc('seq')->first(['seq', 'occurred_at']);
            if ($row === null) {
                $lo = $mid + 1;

                continue;
            }
            if (Carbon::parse($row->occurred_at)->lessThanOrEqualTo($at)) {
                $answer = (int) $row->seq;
                $lo = $mid + 1;
            } else {
                $hi = (int) $row->seq - 1;
            }
        }

        return $answer;
    }

    /** @return array{0: ?int, 1: ?int} the first and last seq, read from the ends of the seq index */
    private function bounds(): array
    {
        $min = DB::table('audit_log')->orderBy('seq')->value('seq');
        $max = DB::table('audit_log')->orderByDesc('seq')->value('seq');

        return [$min !== null ? (int) $min : null, $max !== null ? (int) $max : 0];
    }

    /**
     * Rows per read. Derived from this process's memory limit (an audit entry is read with its
     * payload, about 4 KB), clamped so a small host still reads in small steps. CGA_RECORD_CHECK_CHUNK
     * overrides it.
     */
    private function chunkSize(): int
    {
        $override = (int) env('CGA_RECORD_CHECK_CHUNK', 0);
        if ($override > 0) {
            return $override;
        }
        $limit = $this->memoryLimitBytes();
        $rows = $limit > 0 ? intdiv(intdiv($limit, 16), 4096) : 2000;

        return max(100, min(2000, $rows));
    }

    private function memoryLimitBytes(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return 0;
        }
        $unit = strtolower(substr($raw, -1));
        $value = (int) $raw;

        return match ($unit) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };
    }
}
