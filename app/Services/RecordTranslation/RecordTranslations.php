<?php

namespace App\Services\RecordTranslation;

use App\Models\PublicRecord;
use App\Models\User;
use App\Services\Assistant\NodeAssistant;
use App\Services\Matrix\Translation\LocalStubTranslationProvider;
use App\Services\Matrix\Translation\TranslationProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Lane record-translation (W-0705). Translation of public records into the languages readers chose.
 *
 *   publish   PublicRecordService::publish calls queueAfterPublish(). For each segment of the record
 *             (the title and each paragraph) and each language of this node, a pending row is made in
 *             the translation memory, unless the memory has that segment in that language already.
 *   sweep     RecordTranslationSweep fills the pending rows through the node's engine.
 *   read      read() merges the memory into the record for one language. A segment with no
 *             translation shows in the original. Each translated segment carries its mark:
 *             machine translated or reviewed.
 *   review    a reader of the language corrects a segment and marks it reviewed. Each change is kept
 *             in record_translation_reviews.
 *
 * The original text is always the legal text. A translation is a reading aid only.
 *
 * The engine is the node's own translation engine (the TranslationProvider of the server translation
 * route, when it is a real engine and not the stub), else the node's shared model when the operator
 * allowed it for records. With neither, records stay in the language they were written in, and the
 * registration and record pages say so.
 */
class RecordTranslations
{
    /** The record kinds that are translated. Per-member votes and the person rows are not texts to read. */
    public const TRANSLATED_KINDS = ['bill', 'act', 'minutes', 'opinion', 'statement', 'certification', 'testimony', 'violation', 'correction', 'other'];

    /** Records of these subjects carry ballot texts or candidate names. The page marks them twice. */
    public const BALLOT_SUBJECTS = ['referendum_question', 'election', 'elections', 'candidacy', 'ballot_question'];

    public const STATE_PENDING = 'pending';

    public const STATE_MACHINE = 'machine';

    public const STATE_REVIEWED = 'reviewed';

    public const STATE_FAILED = 'failed';

    /** The highest count the settings page shows exactly. Counts stop there, so no count reads the whole table. */
    public const COUNT_CAP = 10000;

    /** True once the tables were seen by this instance. */
    private bool $tablesSeen = false;

    public function ready(): bool
    {
        return $this->tablesSeen = $this->tablesSeen
            || (Schema::hasTable('record_translation_settings') && Schema::hasTable('record_translation_memory') && Schema::hasTable('record_translation_reviews'));
    }

    public function settings(): ?object
    {
        return $this->ready() ? DB::table('record_translation_settings')->orderBy('created_at')->first() : null;
    }

    /** The language the records of this node are written in. */
    public function sourceLanguage(): string
    {
        return (string) (config('app.locale') ?: 'en');
    }

    /**
     * The languages this node translates public records into. The source language is never one of them.
     *
     * @return list<string>
     */
    public function languages(): array
    {
        $s = $this->settings();
        if ($s === null || $s->languages === null) {
            return [];
        }

        return $this->cleanLanguages((array) json_decode((string) $s->languages, true));
    }

    /**
     * Which engine translates here, without opening any key: own, node_model, or null for none.
     */
    public function engineKind(): ?string
    {
        if (app()->bound(RecordTranslationEngine::class)) {
            return 'own';
        }
        if (! (app(TranslationProvider::class) instanceof LocalStubTranslationProvider)) {
            return 'own';
        }
        $s = $this->settings();
        if ($s !== null && (bool) $s->use_node_model && $this->nodeModelSet()) {
            return 'node_model';
        }

        return null;
    }

    /** The engine that fills the memory now, or null when this node has none. */
    public function engine(): ?RecordTranslationEngine
    {
        if (app()->bound(RecordTranslationEngine::class)) {
            return app(RecordTranslationEngine::class);
        }
        $provider = app(TranslationProvider::class);
        if (! ($provider instanceof LocalStubTranslationProvider)) {
            return new ProviderRecordEngine($provider);
        }
        $s = $this->settings();
        if ($s !== null && (bool) $s->use_node_model) {
            $llm = app(NodeAssistant::class)->model();
            if ($llm !== null) {
                return new NodeModelRecordEngine($llm, app(RecordSegmentTranslator::class));
            }
        }

        return null;
    }

    /** True when the node has a shared model: saved by the operator or set in the node's settings file. */
    public function nodeModelSet(): bool
    {
        $s = app(NodeAssistant::class)->settings();
        if ($s && $s->endpoint && $s->model) {
            return true;
        }

        return (bool) (config('assistant.endpoint') && config('assistant.model'));
    }

    /**
     * What the registration and record pages say about translation. active is true only when this
     * node has an engine and at least one language to translate into.
     *
     * @return array{active: bool, languages: list<string>, source: string}
     */
    public function promise(): array
    {
        try {
            $languages = $this->languages();
            $active = $languages !== [] && $this->engineKind() !== null;
        } catch (\Throwable) {
            $languages = [];
            $active = false;
        }

        return ['active' => $active, 'languages' => $languages, 'source' => $this->sourceLanguage()];
    }

    // ── Publish ──────────────────────────────────────────────────────────────────────────────

    /**
     * Called by PublicRecordService::publish inside the publishing transaction. A failure here never
     * stops the record: the pending rows are written in their own savepoint, and an error is reported
     * and dropped.
     */
    public function queueAfterPublish(PublicRecord $record): void
    {
        if (! in_array((string) $record->kind, self::TRANSLATED_KINDS, true)) {
            return;
        }
        try {
            DB::transaction(fn () => $this->queueRecord($record));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Makes the pending rows for one record. Returns the number of rows made.
     */
    public function queueRecord(PublicRecord $record): int
    {
        if (! in_array((string) $record->kind, self::TRANSLATED_KINDS, true) || ! $this->ready()) {
            return 0;
        }
        $languages = $this->languages();
        if ($languages === []) {
            return 0;
        }

        return $this->queueSegments(RecordSegments::split($record->title, $record->body), $languages);
    }

    /**
     * Pending rows for the segments that the memory does not hold yet in each language.
     *
     * @param  list<array{part: string, text: string, hash: string}>  $segments
     * @param  list<string>  $languages
     */
    public function queueSegments(array $segments, array $languages): int
    {
        if ($segments === [] || $languages === []) {
            return 0;
        }
        $source = $this->sourceLanguage();
        $byHash = [];
        foreach ($segments as $segment) {
            $byHash[$segment['hash']] = $segment['text'];
        }
        $made = 0;
        $now = now();
        foreach ($languages as $lang) {
            $known = [];
            foreach (array_chunk(array_keys($byHash), 500) as $chunk) {
                foreach (DB::table('record_translation_memory')->where('source_lang', $source)->where('target_lang', $lang)->whereIn('source_hash', $chunk)->pluck('source_hash') as $h) {
                    $known[(string) $h] = true;
                }
            }
            $rows = [];
            foreach ($byHash as $hash => $text) {
                if (! isset($known[$hash])) {
                    $rows[] = [
                        'id' => (string) Str::uuid(), 'source_hash' => $hash, 'source_lang' => $source, 'target_lang' => $lang,
                        'engine' => '', 'source_text' => $text, 'translated_text' => null, 'state' => self::STATE_PENDING,
                        'attempts' => 0, 'created_at' => $now, 'updated_at' => $now,
                    ];
                }
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                $made += DB::table('record_translation_memory')->insertOrIgnore($chunk);
            }
        }

        return $made;
    }

    // ── Older records ────────────────────────────────────────────────────────────────────────

    /**
     * True when records published before the languages were chosen still wait to be queued. False
     * when the walk is finished, when no language is chosen, or when this box has no place to keep
     * the walk yet (its database update is not applied).
     */
    public function backfillOpen(): bool
    {
        $s = $this->settings();

        return $s !== null && property_exists($s, 'backfill_done') && ! (bool) $s->backfill_done && $this->languages() !== [];
    }

    /**
     * One bounded step of the walk over the older records, from the newest to the oldest. It queues
     * the segments of at most $limit records that the memory does not hold yet, and saves its place
     * on the settings row, so a stop costs one step and the next sweep goes on. The newest records
     * are queued first, because they are the ones people read.
     *
     * @return array{records: int, queued: int, done: bool}
     */
    public function backfillStep(int $limit): array
    {
        if (! $this->backfillOpen() || ! Schema::hasTable('public_records')) {
            return ['records' => 0, 'queued' => 0, 'done' => true];
        }
        $s = $this->settings();
        $limit = max(1, $limit);
        $query = PublicRecord::query()->whereIn('kind', self::TRANSLATED_KINDS)->orderByDesc('seq')->limit($limit);
        if ($s->backfill_seq !== null) {
            $query->where('seq', '<', (int) $s->backfill_seq);
        }
        $records = $query->get(['seq', 'kind', 'title', 'body']);
        $queued = 0;
        $lowest = $s->backfill_seq;
        DB::transaction(function () use ($records, $s, $limit, &$queued, &$lowest) {
            foreach ($records as $record) {
                $queued += $this->queueRecord($record);
                $lowest = (int) $record->seq;
            }
            DB::table('record_translation_settings')->where('id', $s->id)->update([
                'backfill_seq' => $lowest,
                'backfill_done' => $records->count() < $limit,
                'updated_at' => now(),
            ]);
        });

        return ['records' => $records->count(), 'queued' => $queued, 'done' => $records->count() < $limit];
    }

    // ── Read ─────────────────────────────────────────────────────────────────────────────────

    /**
     * The language a reader sees first: the asked language when this node translates into it, else
     * the first of the reader's own languages that it translates into, else the original.
     */
    public function readerLanguage(?User $user, ?string $asked): string
    {
        $source = $this->sourceLanguage();
        $languages = $this->languages();
        if ($asked !== null && ($asked === $source || in_array($asked, $languages, true))) {
            return $asked;
        }
        $chosen = [];
        if ($user !== null) {
            $chosen = array_merge(is_array($user->languages) ? $user->languages : [], [(string) $user->locale]);
        } else {
            $chosen = [app()->getLocale()];
        }
        foreach ($chosen as $code) {
            // A reader who lists the source language before a target reads the original first.
            if ($code === $source) {
                return $source;
            }
            if (is_string($code) && in_array($code, $languages, true)) {
                return $code;
            }
        }

        return $source;
    }

    /**
     * One record in one language. Each segment shows the translation from the memory with its mark,
     * or the original when the memory has no finished translation of it.
     *
     * @return array<string, mixed>
     */
    public function read(PublicRecord $record, string $lang, ?User $viewer = null): array
    {
        $source = $this->sourceLanguage();
        $segments = RecordSegments::split($record->title, $record->body);
        $found = [];
        $open = [];
        if ($lang !== $source && $this->ready() && $segments !== []) {
            $hashes = array_values(array_unique(array_column($segments, 'hash')));
            foreach (array_chunk($hashes, 500) as $chunk) {
                $rows = DB::table('record_translation_memory')
                    ->where('source_lang', $source)->where('target_lang', $lang)->whereIn('source_hash', $chunk)
                    ->get(['id', 'source_hash', 'translated_text', 'state', 'engine', 'updated_at']);
                foreach ($rows as $row) {
                    if (! in_array($row->state, [self::STATE_MACHINE, self::STATE_REVIEWED], true)) {
                        // A pending or failed row: a reviewer may write its translation.
                        $open[$row->source_hash] = (string) $row->id;

                        continue;
                    }
                    $old = $found[$row->source_hash] ?? null;
                    // A reviewed translation wins over a machine one. Between two of one kind the newer wins.
                    if ($old === null || ($row->state === self::STATE_REVIEWED && $old->state !== self::STATE_REVIEWED)
                        || ($row->state === $old->state && (string) $row->updated_at > (string) $old->updated_at)) {
                        $found[$row->source_hash] = $row;
                    }
                }
            }
        }
        $out = [];
        $translated = 0;
        foreach ($segments as $i => $segment) {
            $row = $found[$segment['hash']] ?? null;
            $has = $row !== null && trim((string) $row->translated_text) !== '';
            if ($has) {
                $translated++;
            }
            $out[] = [
                'index' => $i,
                'part' => $segment['part'],
                'original' => $segment['text'],
                'text' => $has ? (string) $row->translated_text : $segment['text'],
                // original: no finished translation, so the original shows.
                'state' => $has ? (string) $row->state : 'original',
                'memory_id' => $has ? (string) $row->id : ($open[$segment['hash']] ?? null),
            ];
        }
        $total = count($segments);

        return [
            'record' => [
                'seq' => (int) $record->seq,
                'kind' => (string) $record->kind,
                'published_at' => $record->published_at?->toIso8601String(),
                'ballot' => in_array((string) $record->subject_type, self::BALLOT_SUBJECTS, true) || $record->kind === 'certification',
            ],
            'language' => $lang,
            'source_language' => $source,
            'languages' => $this->languages(),
            'segments' => $out,
            'translated' => $translated,
            'total' => $total,
            // complete is true only when every segment has a finished translation.
            'complete' => $lang !== $source && $total > 0 && $translated === $total,
            'can_review' => $lang !== $source && $this->canReview($viewer, $lang),
            'promise' => $this->promise(),
        ];
    }

    // ── Review ───────────────────────────────────────────────────────────────────────────────

    /**
     * Who may correct a translation: the rule of the interface translation review. A person who reads
     * the language (their interface language, or a language on their record), or the operator.
     */
    public function canReview(?User $user, string $lang): bool
    {
        if ($user === null) {
            return false;
        }
        if ($user->is_operator) {
            return true;
        }
        if ((string) $user->locale === $lang) {
            return true;
        }

        return is_array($user->languages) && in_array($lang, $user->languages, true);
    }

    /**
     * A reviewer corrects one segment, or accepts it as it is, and marks it reviewed.
     * Returns a problem sentence, or null when it was saved.
     */
    public function review(User $user, string $memoryId, ?string $text): ?string
    {
        if (! $this->ready()) {
            return __('This box has no translation memory yet.');
        }
        $row = DB::table('record_translation_memory')->where('id', $memoryId)->first();
        if ($row === null) {
            return __('This segment was not found.');
        }
        if (! $this->canReview($user, (string) $row->target_lang)) {
            return __('Only people who read this language can review it. Add the language on your record, then try again.');
        }
        $text = $text !== null ? trim($text) : null;
        $new = ($text !== null && $text !== '') ? $text : (string) $row->translated_text;
        if (trim($new) === '') {
            return __('Write the translation first.');
        }
        DB::transaction(function () use ($row, $user, $new) {
            DB::table('record_translation_reviews')->insert([
                'id' => (string) Str::uuid(), 'memory_id' => $row->id, 'user_id' => $user->id,
                'previous_text' => $row->translated_text, 'new_text' => $new, 'previous_state' => $row->state, 'created_at' => now(),
            ]);
            DB::table('record_translation_memory')->where('id', $row->id)->update([
                'translated_text' => $new, 'state' => self::STATE_REVIEWED, 'reviewed_by' => $user->id, 'reviewed_at' => now(), 'updated_at' => now(),
            ]);
        });

        return null;
    }

    /**
     * The changes made to one segment, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function history(string $memoryId): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = DB::table('record_translation_reviews')->where('memory_id', $memoryId)->orderByDesc('created_at')->limit(50)->get();
        // Names of the few reviewers on this list, read by id. No scan of the people table.
        $names = DB::table('users')->whereIn('id', $rows->pluck('user_id')->unique()->values()->all())->get(['id', 'name', 'display_name'])->keyBy('id');

        return $rows->map(fn ($r) => [
            'at' => (string) $r->created_at,
            'by' => ($n = $names->get($r->user_id)) ? (string) ($n->display_name ?: $n->name) : null,
            'previous' => $r->previous_text,
            'new' => $r->new_text,
            'previous_state' => $r->previous_state,
        ])->values()->all();
    }

    // ── Settings ─────────────────────────────────────────────────────────────────────────────

    /**
     * The operator saves the languages and whether the node's shared model may translate records.
     *
     * @param  list<string>  $languages
     */
    public function save(User $operator, array $languages, bool $useNodeModel): void
    {
        if (! $this->ready()) {
            throw ValidationException::withMessages(['languages' => __('This box needs its database update first.')]);
        }
        $clean = $this->cleanLanguages($languages);
        $old = $this->settings();
        $id = $old->id ?? (string) Str::uuid();
        $values = [
            'languages' => json_encode($clean),
            'use_node_model' => $useNodeModel,
            'set_by' => $operator->id,
            'created_at' => $old->created_at ?? now(),
            'updated_at' => now(),
        ];
        // A language that was not chosen before: the older records are walked again, so the records
        // published before this choice are queued for it too.
        $before = $old !== null && $old->languages !== null ? $this->cleanLanguages((array) json_decode((string) $old->languages, true)) : [];
        if (array_diff($clean, $before) !== [] && Schema::hasColumn('record_translation_settings', 'backfill_done')) {
            $values['backfill_seq'] = null;
            $values['backfill_done'] = false;
        }
        DB::table('record_translation_settings')->updateOrInsert(['id' => $id], $values);
    }

    /** Failed segments go back to pending, so the next sweep tries them again. Returns the number. */
    public function retryFailed(): int
    {
        if (! $this->ready()) {
            return 0;
        }

        return DB::table('record_translation_memory')->where('state', self::STATE_FAILED)
            ->update(['state' => self::STATE_PENDING, 'attempts' => 0, 'updated_at' => now()]);
    }

    /**
     * What the settings page shows. Everyone reads it. Only the operator changes it.
     *
     * @return array<string, mixed>
     */
    public function summary(?User $viewer): array
    {
        $s = $this->settings();
        $options = [];
        foreach ((array) config('locales.locales', []) as $code => $row) {
            if (is_string($code) && $code !== $this->sourceLanguage()) {
                $options[] = ['code' => $code, 'name' => (string) ($row['name'] ?? $code), 'endonym' => (string) ($row['endonym'] ?? $code)];
            }
        }
        $counts = [];
        foreach ([self::STATE_PENDING, self::STATE_MACHINE, self::STATE_REVIEWED, self::STATE_FAILED] as $state) {
            $counts[$state] = $this->ready() ? $this->cappedCount($state) : 0;
        }

        return [
            'ready' => $this->ready(),
            'can_manage' => (bool) ($viewer?->is_operator),
            'source_language' => $this->sourceLanguage(),
            'languages' => $this->languages(),
            'options' => $options,
            'use_node_model' => (bool) ($s->use_node_model ?? false),
            'node_model_set' => $this->nodeModelSet(),
            'engine' => $this->engineKind(),
            'promise' => $this->promise(),
            'counts' => $counts,
            'count_cap' => self::COUNT_CAP,
            // True while records published before a language was chosen still wait to be queued.
            'older_records_waiting' => $this->backfillOpen(),
            'last_sweep' => $s && $s->last_sweep_at ? [
                'at' => (string) $s->last_sweep_at,
                'filled' => (int) $s->last_sweep_filled,
                'failed' => (int) $s->last_sweep_failed,
                'left' => (int) $s->last_sweep_left,
                'note' => $s->last_sweep_note,
            ] : null,
        ];
    }

    /** The number of rows in one state, up to COUNT_CAP + 1. */
    public function cappedCount(string $state): int
    {
        return DB::query()->fromSub(
            DB::table('record_translation_memory')->select('id')->where('state', $state)->limit(self::COUNT_CAP + 1),
            'capped'
        )->count();
    }

    /**
     * @param  array<mixed>  $languages
     * @return list<string>
     */
    private function cleanLanguages(array $languages): array
    {
        $registry = (array) config('locales.locales', []);
        $source = $this->sourceLanguage();
        $out = [];
        foreach ($languages as $code) {
            if (is_string($code) && $code !== $source && isset($registry[$code]) && ! in_array($code, $out, true)) {
                $out[] = $code;
            }
        }

        return $out;
    }
}
