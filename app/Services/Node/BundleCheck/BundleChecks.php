<?php

namespace App\Services\Node\BundleCheck;

use App\Services\Node\BundlePrograms;
use App\Services\Node\Bundles;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane bundle-check (W-0747). The one owner of the checks before an install or a removal, and of
 * the decision taken on each.
 *
 *   install      runs InstallCheck over a catalogue program, the programs of a bundle, or a
 *                declaration a person pasted (a host package or a program from elsewhere)
 *   removal      runs RemovalCheck
 *   decide       records stop, proceed or confirm on a check. A held install goes on only after the
 *                node operator confirms it. A guest and a person who is not the operator cannot confirm.
 *   removeData   records the separate, named and confirmed act of removing the data that stays
 *   cleared      the gate: may this catalogue program start now?
 *
 * Every check shown is stored with its result. The decision is written on the same row.
 */
class BundleChecks
{
    public const TABLE = 'bundle_checks';

    public const DECISIONS = ['stop' => 'stopped', 'proceed' => 'proceeded', 'confirm' => 'confirmed'];

    private ?bool $ready = null;

    public function __construct(private readonly BoxFacts $facts, private readonly RemovalCheck $removal) {}

    /** True when this node has the table for the checks. */
    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable(self::TABLE);
    }

    /**
     * The install check of one catalogue program.
     *
     * @return array<string, mixed>|null
     */
    public function forProgram(string $programId): ?array
    {
        $declaration = BundleDeclarations::program($programId);
        if ($declaration === null) {
            return null;
        }

        return InstallCheck::run($declaration, $this->facts->read($programId), \App\Support\Words::of((array) config('bundle_check'), ['sentences', 'label', 'levels', 'parts']));
    }

    /**
     * The install check of a declaration a person gave. It is never treated as part of the catalogue.
     *
     * @param  array<string, mixed>  $declaration
     * @return array<string, mixed>
     */
    public function forDeclaration(array $declaration): array
    {
        $declaration['origin'] = 'declared';

        return InstallCheck::run($declaration, $this->facts->read(), \App\Support\Words::of((array) config('bundle_check'), ['sentences', 'label', 'levels', 'parts']));
    }

    /**
     * The install check of a bundle: one check for each program it runs on the box. A bundle with no
     * program adds pages and tools inside this app only. Its score is that of its weakest program.
     *
     * @return array<string, mixed>|null
     */
    public function forBundle(string $bundleId): ?array
    {
        $bundle = Bundles::find($bundleId);
        if ($bundle === null) {
            return null;
        }
        $checks = [];
        foreach (BundlePrograms::forBundle($bundleId) as $programId) {
            $check = $this->forProgram($programId);
            if ($check !== null) {
                $checks[] = ['program' => $programId] + $check;
            }
        }
        $threshold = (int) config('bundle_check.hold_below', 60);
        $score = $checks === [] ? 100 : min(array_column($checks, 'score'));

        return [
            'name' => (string) $bundle['name'], 'kind' => 'bundle', 'score' => $score, 'threshold' => $threshold,
            'held' => $score < $threshold, 'hash' => hash('sha256', implode('|', array_column($checks, 'hash'))),
            'programs' => $checks,
            'note' => $checks === [] ? __('It adds pages and assistant tools inside this app. It starts no program on the box.') : null,
        ];
    }

    /**
     * Stores a check that was shown. Returns the row id.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>|null  $declaration
     */
    public function record(string $kind, string $subjectKind, string $subject, string $name, ?array $declaration, array $result, ?string $userId): string
    {
        $id = (string) Str::uuid();
        $now = now();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'kind' => $kind, 'subject_kind' => $subjectKind, 'subject' => mb_substr($subject, 0, 80), 'subject_name' => mb_substr($name, 0, 120),
            'declaration' => $declaration === null ? null : json_encode($declaration),
            'declaration_hash' => isset($result['hash']) ? (string) $result['hash'] : null,
            'score' => isset($result['score']) ? (int) $result['score'] : null,
            'threshold' => isset($result['threshold']) ? (int) $result['threshold'] : null,
            'held' => (bool) ($result['held'] ?? false),
            'result' => json_encode($result), 'decision' => 'shown', 'checked_by' => $userId,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return $id;
    }

    /** @return object|null one stored check */
    public function find(string $id): ?object
    {
        return $this->ready() ? DB::table(self::TABLE)->where('id', $id)->first() : null;
    }

    /**
     * Records a decision on a check. Returns null when it is saved, or [status, sentence] when not.
     *
     *   stop     the person who asked for the check, or the operator
     *   proceed  the same people, and only when the check does not hold the install
     *   confirm  only the node operator, and only on a held install
     *
     * A program or a package runs on the box, so only the operator goes on with its install or removal.
     * Confirming a held bundle also confirms each of its held programs, so their start is no longer held.
     *
     * @return array{0: int, 1: string}|null
     */
    public function decide(object $check, string $action, string $userId, bool $operator): ?array
    {
        if (! isset(self::DECISIONS[$action])) {
            return [422, __('That choice does not exist.')];
        }
        if ($check->decision !== 'shown') {
            return [422, __('This check is already decided. Run the check again.')];
        }
        $own = (string) $check->checked_by === $userId;
        $held = (bool) $check->held;
        $onBox = in_array($check->subject_kind, ['program', 'package'], true);

        if ($action === 'confirm') {
            if (! $operator) {
                return [403, __('Only the box operator confirms a held install.')];
            }
            if ($check->kind !== 'install' || ! $held) {
                return [422, __('Only a held install needs a confirmation. Choose to go on instead.')];
            }
        } elseif (! $own && ! $operator) {
            return [403, __('Only the person who ran the check, or the box operator, decides on it.')];
        } elseif ($action === 'proceed') {
            if ($held && $check->kind === 'install') {
                return [422, __('This install is held by its check. The box operator confirms it on the card.')];
            }
            if ($onBox && ! $operator) {
                return [403, __('Only the box operator adds or removes a program on the box.')];
            }
        }

        $now = now();
        $updated = DB::table(self::TABLE)->where('id', $check->id)->where('decision', 'shown')->update([
            'decision' => self::DECISIONS[$action], 'decided_by' => $userId, 'decided_at' => $now, 'updated_at' => $now,
        ]);
        if ($updated !== 1) {
            return [422, __('This check is already decided. Run the check again.')];
        }

        if ($action === 'confirm' && $check->subject_kind === 'bundle') {
            $result = json_decode((string) $check->result, true) ?: [];
            foreach ((array) ($result['programs'] ?? []) as $program) {
                if (! empty($program['held'])) {
                    $childId = $this->record('install', 'program', (string) $program['program'], (string) $program['name'], null, $program, (string) $check->checked_by);
                    DB::table(self::TABLE)->where('id', $childId)->update(['decision' => 'confirmed', 'decided_by' => $userId, 'decided_at' => $now]);
                }
            }
        }

        return null;
    }

    /**
     * The gate before a catalogue program starts. True when its check does not hold it, or when the
     * node operator confirmed a check of this same declaration. A node without the table is not gated.
     */
    public function cleared(string $programId): bool
    {
        if (! $this->ready()) {
            return true;
        }
        $check = $this->forProgram($programId);
        if ($check === null || ! $check['held']) {
            return true;
        }

        return DB::table(self::TABLE)->where('subject', $programId)->where('subject_kind', 'program')->where('kind', 'install')
            ->where('decision', 'confirmed')->where('declaration_hash', $check['hash'])->exists();
    }

    /**
     * The removal check of a bundle or a program.
     *
     * @return array<string, mixed>|null
     */
    public function removal(string $subjectKind, string $subjectId, string $userId, bool $operator): ?array
    {
        return $this->removal->run($subjectKind, $subjectId, $userId, $operator);
    }

    /**
     * The separate act of removing the data that stays after a removal. Only the node operator does
     * it, and only after typing the name of what the data belongs to. The act is recorded with the
     * places named. The host step does not delete folders: the result says which folders the
     * operator deletes on the box.
     *
     * @return array{0: int, 1: string}|array{id: string, places: list<string>, text: string}
     */
    public function removeData(object $removalCheck, string $typedName, string $userId, bool $operator): array
    {
        if (! $operator) {
            return [403, __('Only the box operator removes data from the box.')];
        }
        if ($removalCheck->kind !== 'remove') {
            return [422, __('Run the removal check first.')];
        }
        if (mb_strtolower(trim($typedName)) !== mb_strtolower(trim((string) $removalCheck->subject_name))) {
            return [422, __('Type the name exactly as shown to confirm.')];
        }
        $result = json_decode((string) $removalCheck->result, true) ?: [];
        $places = array_values(array_map('strval', (array) ($result['keeps']['places'] ?? [])));
        if ($places === []) {
            return [422, __('It keeps no data folder on the box.')];
        }
        $text = __('Removal of the data is recorded. The host step does not delete folders. On the box, in the application folder, delete: :places.', ['places' => ReaderLanguage::list($places)]);
        $id = $this->record('remove_data', (string) $removalCheck->subject_kind, (string) $removalCheck->subject, (string) $removalCheck->subject_name, null,
            ['places' => $places, 'removal_check' => (string) $removalCheck->id, 'text' => $text], $userId);
        DB::table(self::TABLE)->where('id', $id)->update(['decision' => 'confirmed', 'decided_by' => $userId, 'decided_at' => now()]);

        return ['id' => $id, 'places' => $places, 'text' => $text];
    }

    /**
     * The last checks, newest first, for the page. The node operator reads every check. Any other
     * person reads only the checks they ran.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(string $userId, bool $operator, int $limit = 10): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table(self::TABLE)->when(! $operator, fn ($q) => $q->where('checked_by', $userId))->orderByDesc('created_at')->limit($limit)
            ->get(['id', 'kind', 'subject_kind', 'subject', 'subject_name', 'score', 'held', 'decision', 'created_at', 'decided_at'])
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'kind' => (string) $r->kind, 'subject_kind' => (string) $r->subject_kind, 'subject' => (string) $r->subject,
                'name' => (string) $r->subject_name, 'score' => $r->score === null ? null : (int) $r->score, 'held' => (bool) $r->held,
                'decision' => (string) $r->decision, 'created_at' => (string) $r->created_at, 'decided_at' => $r->decided_at === null ? null : (string) $r->decided_at,
            ])->all();
    }
}
