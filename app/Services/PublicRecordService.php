<?php

namespace App\Services;

use App\Models\PublicRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * C-1 (WF-SYS-03) — the ONLY write path into `public_records`, the
 * curated public register (distinct from the raw audit chain).
 *
 * publish() runs INSIDE the caller's transaction (callers are engine
 * handlers and services already inside ConstitutionalEngine::file()'s
 * transaction): it appends a 'records/published' chain entry first, then
 * inserts the record row carrying that entry's seq in `audit_seq` —
 * sealing the record into the chain. Insert-after-append because the
 * table is append-only (a back-filling UPDATE would be blocked by the
 * immutability trigger).
 *
 * HARD RULE enforced HERE, not in callers (WF-SYS-03 content discipline):
 * never ballot content, never raw coordinates. Chamber vote casts are
 * PUBLIC by constitutional mandate (Art. II §2) and pass freely; the
 * guard blocks the subject types whose content is constitutionally
 * secret/private.
 */
class PublicRecordService
{
    /**
     * Subject types whose content may never reach the public register
     * (ballot secrecy, Art. II §2; location privacy, Art. I posture).
     */
    public const FORBIDDEN_SUBJECT_TYPES = [
        'ballot',
        'ballot_envelope',
        'location_ping',
        'residency_claim_pings',
        // Phase K-1 — the local-only social graph never reaches the public register / chain
        // (a tripwire; the real boundary is that these are plain inserts that never publish()).
        'social_reaction',
        'social_follow',
        'social_membership',
        // Phase K-2 — the learner's node-local resume state never publishes or
        // federates; the filed F-EDU-001 is what travels (§5.2 READING RULE).
        'education_progress',
    ];

    /** public_records.title is varchar(255). */
    public const MAX_TITLE_CHARS = 255;

    public function __construct(
        private readonly AuditService $audit,
    ) {
    }

    /** A headline that fits public_records.title: at most MAX_TITLE_CHARS characters, cut with three dots. */
    public static function fitTitle(string $title): string
    {
        return mb_strlen($title) > self::MAX_TITLE_CHARS
            ? mb_substr($title, 0, self::MAX_TITLE_CHARS - 3).'...'
            : $title;
    }

    /**
     * Publish one record. Returns the inserted PublicRecord (with seq).
     *
     * @param  string       $kind     one of PublicRecord::KINDS
     * @param  string       $title    headline (public)
     * @param  string|null  $body     full text (public)
     * @param  array{
     *     actor_user_id?: ?string, actor_display?: ?string,
     *     jurisdiction_id?: ?string, legislature_id?: ?string,
     *     via_form?: ?string, via_workflow?: ?string, via_clock?: ?string,
     *     subject_type?: ?string, subject_id?: ?string,
     *     supersedes_record_id?: ?string, translations?: array
     * } $attrs
     */
    public function publish(string $kind, string $title, ?string $body = null, array $attrs = []): PublicRecord
    {
        if (! in_array($kind, PublicRecord::KINDS, true)) {
            throw new InvalidArgumentException(__('Unknown public-record kind [:kind].', ['kind' => $kind]));
        }

        // public_records.title holds 255 characters. A headline made from parts (a verdict names the
        // case title, the docket number and the outcome) can be longer than its parts allow alone;
        // PostgreSQL refused the whole act. The headline is cut to fit; the body holds the full text.
        $title = self::fitTitle($title);

        $subjectType = $attrs['subject_type'] ?? null;

        if ($subjectType !== null
            && in_array(strtolower((string) $subjectType), self::FORBIDDEN_SUBJECT_TYPES, true)) {
            throw new InvalidArgumentException(
                "public_records may never carry [{$subjectType}] content. Ballot secrecy / location privacy (WF-SYS-03)."
            );
        }

        $insert = function () use ($kind, $title, $body, $attrs, $subjectType): PublicRecord {
            $id = (string) Str::uuid7();

            // Seal first: the chain entry names the record id; the record
            // row carries the entry's seq. Same transaction — no record
            // without its entry, no entry without its record.
            //
            // BATCH MODE (one-entry-per-legislature ruling 2026-09-06): during
            // mass provisioning the append is buffered into the legislature's
            // single entry, so the seq is not known yet. The record is created
            // with a null audit_seq and registered for backfill; commitBatch
            // sets it to the one committed entry. The forbidden-subject and
            // same-transaction guarantees are unchanged.
            $act = [
                'module' => 'records',
                'event' => 'published',
                'payload' => [
                    'record_id'    => $id,
                    'kind'         => $kind,
                    'title'        => $title,
                    'subject_type' => $subjectType,
                    'subject_id'   => $attrs['subject_id'] ?? null,
                    'via_form'     => $attrs['via_form'] ?? null,
                    'via_workflow' => $attrs['via_workflow'] ?? null,
                    'via_clock'    => $attrs['via_clock'] ?? null,
                ],
                'ref' => $attrs['via_form'] ?? $attrs['via_clock'] ?? $attrs['via_workflow'] ?? null,
                'actorId' => $attrs['actor_user_id'] ?? null,
                'jurisdictionId' => $attrs['jurisdiction_id'] ?? null,
            ];

            $attributes = [
                'id'                   => $id,
                'kind'                 => $kind,
                'title'                => $title,
                'body'                 => $body,
                'actor_user_id'        => $attrs['actor_user_id'] ?? null,
                'actor_display'        => $attrs['actor_display'] ?? null,
                'jurisdiction_id'      => $attrs['jurisdiction_id'] ?? null,
                'legislature_id'       => $attrs['legislature_id'] ?? null,
                'via_form'             => $attrs['via_form'] ?? null,
                'via_workflow'         => $attrs['via_workflow'] ?? null,
                'via_clock'            => $attrs['via_clock'] ?? null,
                'subject_type'         => $subjectType,
                'subject_id'           => $attrs['subject_id'] ?? null,
                'audit_seq'            => null,
                'translations'         => $attrs['translations'] ?? [],
                'supersedes_record_id' => $attrs['supersedes_record_id'] ?? null,
                'published_at'         => now(),
            ];

            if (\App\Services\Demo\RepairChairAudit::active()) {
                $record = (new PublicRecord)->forceFill($attributes + ['created_at' => now()]);
                \App\Services\Demo\RepairChairAudit::publications([[$act + ['rejected' => false, 'blockedReason' => null], $record->getAttributes()]]);
                return $record;
            }
            $entry = $this->audit->append(...$act);
            $attributes['audit_seq'] = $this->audit->isBatching() ? null : (int) $entry->seq;
            $record = PublicRecord::create($attributes);
            // Lane record-translation (W-0705): pending translation rows for the record languages of this node.
            app(\App\Services\RecordTranslation\RecordTranslations::class)->queueAfterPublish($record);

            return $record;
        };

        return DB::transactionLevel() > 0 ? $insert() : DB::transaction($insert);
    }

    /**
     * BULK publish (2026-09-07). Exactly the rows publish() writes N times —
     * one buffered audit 'records/published' act a record and one public_records
     * row a record, same forbidden-subject guard — but the rows land in ONE
     * chunked bulk insert instead of N model INSERTs. Built for the sim's bulk
     * vote cast (ChamberVoteService::castManyYes), where a chamber vote publishes
     * one public record per member. Returns the record ids in INPUT ORDER so the
     * caller can attach each to its row.
     *
     * @param  list<array{kind:string,title:string,body:?string,attrs:array}>  $records
     * @return list<string>  the created record ids, in order
     */
    public function publishMany(array $records): array
    {
        if ($records === []) {
            return [];
        }

        // Same guards as publish(), for every record, BEFORE any write.
        foreach ($records as $i => $r) {
            $records[$i]['title'] = self::fitTitle((string) $r['title']);
            if (! in_array($r['kind'], PublicRecord::KINDS, true)) {
                throw new InvalidArgumentException(__('Unknown public-record kind [:kind].', ['kind' => $r['kind']]));
            }
            $st = $r['attrs']['subject_type'] ?? null;
            if ($st !== null && in_array(strtolower((string) $st), self::FORBIDDEN_SUBJECT_TYPES, true)) {
                throw new InvalidArgumentException(
                    "public_records may never carry [{$st}] content. Ballot secrecy / location privacy (WF-SYS-03)."
                );
            }
        }

        $insert = function () use ($records): array {
            $now = now();
            $ids = [];
            $rows = []; $pairs = [];

            foreach ($records as $r) {
                $id = (string) Str::uuid7();
                $ids[] = $id;
                $attrs = $r['attrs'];
                $subjectType = $attrs['subject_type'] ?? null;

                // Seal each record with its own chain act, exactly as publish()
                // — buffered by the caller's batch (audit_seq null then), or
                // sealed inline otherwise.
                $act = [
                    'module' => 'records',
                    'event' => 'published',
                    'payload' => [
                        'record_id'    => $id,
                        'kind'         => $r['kind'],
                        'title'        => $r['title'],
                        'subject_type' => $subjectType,
                        'subject_id'   => $attrs['subject_id'] ?? null,
                        'via_form'     => $attrs['via_form'] ?? null,
                        'via_workflow' => $attrs['via_workflow'] ?? null,
                        'via_clock'    => $attrs['via_clock'] ?? null,
                    ],
                    'ref' => $attrs['via_form'] ?? $attrs['via_clock'] ?? $attrs['via_workflow'] ?? null,
                    'actorId' => $attrs['actor_user_id'] ?? null,
                    'jurisdictionId' => $attrs['jurisdiction_id'] ?? null,
                ];

                $row = [
                    'id'                   => $id,
                    'kind'                 => $r['kind'],
                    'title'                => $r['title'],
                    'body'                 => $r['body'] ?? null,
                    'actor_user_id'        => $attrs['actor_user_id'] ?? null,
                    'actor_display'        => $attrs['actor_display'] ?? null,
                    'jurisdiction_id'      => $attrs['jurisdiction_id'] ?? null,
                    'legislature_id'       => $attrs['legislature_id'] ?? null,
                    'via_form'             => $attrs['via_form'] ?? null,
                    'via_workflow'         => $attrs['via_workflow'] ?? null,
                    'via_clock'            => $attrs['via_clock'] ?? null,
                    'subject_type'         => $subjectType,
                    'subject_id'           => $attrs['subject_id'] ?? null,
                    'audit_seq'            => null,
                    'translations'         => json_encode($attrs['translations'] ?? []),
                    'supersedes_record_id' => $attrs['supersedes_record_id'] ?? null,
                    'published_at'         => $now,
                    'created_at'           => $now,
                ];
                if (\App\Services\Demo\RepairChairAudit::active()) {
                    // Raw insert attributes: normalize timestamps exactly as the model does.
                    $row['published_at'] = $now->toDateTimeString();
                    $row['created_at'] = $now->toDateTimeString();
                    $pairs[] = [$act + ['rejected' => false, 'blockedReason' => null], $row];
                } else {
                    $entry = $this->audit->append(...$act);
                    $row['audit_seq'] = $this->audit->isBatching() ? null : (int) $entry->seq;
                    $rows[] = $row;
                }
            }

            if ($pairs !== []) { \App\Services\Demo\RepairChairAudit::publications($pairs); }
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('public_records')->insert($chunk);
            }

            return $ids;
        };

        return DB::transactionLevel() > 0 ? $insert() : DB::transaction($insert);
    }
}
