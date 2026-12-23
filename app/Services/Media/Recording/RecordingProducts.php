<?php

namespace App\Services\Media\Recording;

use App\Models\User;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Worker\Kinds\AudioJob;
use App\Services\Media\Worker\Kinds\CaptionsJob;
use App\Services\Media\Worker\Kinds\TakesJob;
use App\Services\Media\Worker\Kinds\ThumbnailsJob;
use App\Services\Media\Worker\Kinds\TranscriptJob;
use App\Services\Media\Worker\Kinds\TrimJob;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaWorker;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane raw-recording (W-0635). The products of one raw recording, as the project page shows them:
 * a transcript, the list of repeated lines, a trimmed master, an audio file, a caption file and
 * thumbnails. Each product is an item of the project. Each comes from one job of the media worker.
 *
 * Reading follows the project: a person who sees the project (Audience, through ContentProjects)
 * reads its products. Changing follows the project too: only the owner person, or an officer of
 * the owning organization, queues a job or accepts the lines to remove.
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class RecordingProducts
{
    /** The stages of one recording, in the order of the plan, with the kind of job of each. */
    public const STAGES = [
        'transcript' => TranscriptJob::KEY,
        'takes' => TakesJob::KEY,
        'trim' => TrimJob::KEY,
        'audio' => AudioJob::KEY,
        'captions' => CaptionsJob::KEY,
        'thumbnails' => ThumbnailsJob::KEY,
    ];

    /** The kinds of item a raw recording may be. */
    public const SOURCES = ['recording', 'cut'];

    /** The most lines of a list of repeated lines one page read returns. */
    private const REVIEW_LINES = 5000;

    /** The most items and jobs of one project read for one recording. */
    private const LIMIT = 500;

    private const NOT_FOUND = 'That recording was not found in this project.';

    private const MANAGERS_ONLY = 'Only the owner of the project changes it. For an organization that is an officer.';

    public function __construct(
        private readonly ContentProjects $projects,
        private readonly MediaOwnerFolder $folder,
        private readonly MediaWorker $worker,
    ) {}

    // ── Reading ──────────────────────────────────────────────────────────────────────────────

    /**
     * Every stage of one recording: its state, the job that made or makes it, and its items.
     * Null when the person does not see the project or the recording is not in it.
     *
     * @return array<string, mixed>|null
     */
    public function status(User $user, string $projectId, string $recordingId): ?array
    {
        $p = $this->projects->find($projectId);
        if ($p === null || ! $this->projects->sees((string) $user->getKey(), $p)) {
            return null;
        }
        $items = $this->items((string) $p->id);
        $recording = $items->first(fn ($i) => (string) $i->id === $recordingId && in_array($i->kind, self::SOURCES, true));
        if ($recording === null) {
            return null;
        }
        $chain = $this->chain($items, $recordingId);
        $jobs = $this->jobs((string) $p->id);
        $canManage = $this->projects->manages($user, $p);

        $stages = [];
        foreach (self::STAGES as $stage => $kind) {
            $made = $this->made($stage, $items, $chain, $recordingId);
            $job = $this->latestJob($jobs, $kind, $this->inputsOf($stage, $chain, $recordingId));
            $input = $this->inputFor($stage, $chain, $recordingId);
            $state = $this->state($stage, $made, $job, $chain, $input);
            $stages[] = [
                'stage' => $stage, 'kind' => $kind, 'state' => $state,
                'job' => $job === null ? null : $this->worker->view($job),
                'items' => $made->map(fn ($i) => ['id' => (string) $i->id, 'kind' => (string) $i->kind, 'name' => (string) $i->name,
                    'path' => (string) $i->path, 'lang' => $i->lang])->values()->all(),
                'can_run' => $canManage && $p->status === 'active' && is_array($input),
                'needs' => is_string($input) ? $input : null,
            ];
        }

        return [
            'recording' => ['id' => (string) $recording->id, 'name' => (string) $recording->name, 'path' => (string) $recording->path],
            'stages' => $stages,
            'takes_item_id' => $chain['takes'] !== null ? (string) $chain['takes']->id : null,
            'can_manage' => $canManage,
            'preparing' => $this->preparing($jobs, self::planIds($chain, $recordingId)),
        ];
    }

    /**
     * The list of repeated lines for the owner to read: every line with its times, the lines the
     * method proposes to remove, and the lines that are now set to be removed.
     *
     * @return array<string, mixed>|null
     */
    public function review(User $user, string $projectId, string $takesId): ?array
    {
        $p = $this->projects->find($projectId);
        if ($p === null || ! $this->projects->sees((string) $user->getKey(), $p)) {
            return null;
        }
        $item = $this->takesItem((string) $p->id, $takesId);
        if ($item === null) {
            return null;
        }
        $doc = $this->readTakes($p, $item);
        $facts = self::facts($item);
        $lines = [];
        foreach (array_slice($doc['segments'] ?? [], 0, self::REVIEW_LINES) as $s) {
            $lines[] = ['i' => (int) ($s['i'] ?? 0), 'start' => (float) ($s['start'] ?? 0), 'end' => (float) ($s['end'] ?? 0),
                'text' => (string) ($s['text'] ?? ''), 'repeat_of' => isset($s['repeat_of']) ? (int) $s['repeat_of'] : null];
        }

        return [
            'item_id' => (string) $item->id, 'name' => (string) $item->name, 'readable' => $doc !== null,
            'lines' => $lines, 'more' => max(0, count($doc['segments'] ?? []) - self::REVIEW_LINES),
            'proposed' => array_values(array_map('intval', (array) ($facts['proposed'] ?? []))),
            'removals' => array_values(array_map('intval', (array) ($facts['removals'] ?? []))),
            'accepted' => ! empty($facts['accepted']), 'accepted_at' => $facts['accepted_at'] ?? null,
            'can_manage' => $this->projects->manages($user, $p),
        ];
    }

    // ── Changing ─────────────────────────────────────────────────────────────────────────────

    /**
     * "Prepare this recording": queues the transcript as the first job of the plan. The plan goes
     * on by itself up to the list of repeated lines, and again after the owner accepts it.
     */
    public function prepare(User $user, string $projectId, string $recordingId, string $lang = 'auto'): ?string
    {
        [$p, $problem] = $this->managedRecording($user, $projectId, $recordingId);
        if ($problem !== null) {
            return $problem;
        }
        $chain = $this->chain($this->items((string) $p->id), $recordingId);
        if ($this->preparing($this->jobs((string) $p->id), self::planIds($chain, $recordingId))) {
            return __('This recording is already being prepared. Its jobs are in the list below.');
        }
        $out = $this->projects->queue($user, (string) $p->id, TranscriptJob::KEY, ['item_id' => $recordingId, 'lang' => $lang, 'prepare' => true]);

        return $out['error'] ?? null;
    }

    /** Queues one stage alone, from the newest products of the stages before it. */
    public function runStage(User $user, string $projectId, string $recordingId, string $stage): ?string
    {
        if (! isset(self::STAGES[$stage])) {
            return __('That choice does not exist.');
        }
        [$p, $problem] = $this->managedRecording($user, $projectId, $recordingId);
        if ($problem !== null) {
            return $problem;
        }
        $input = $this->inputFor($stage, $this->chain($this->items((string) $p->id), $recordingId), $recordingId);
        if (is_string($input)) {
            return $input;
        }
        $out = $this->projects->queue($user, (string) $p->id, self::STAGES[$stage], $input);

        return $out['error'] ?? null;
    }

    /**
     * The owner accepts the lines to remove, as proposed or changed. When the list came from
     * "Prepare this recording", the trimmed master is queued next.
     *
     * @param  list<int>  $removals  the numbers of the lines to remove
     */
    public function accept(User $user, string $projectId, string $takesId, array $removals): ?string
    {
        $p = $this->projects->find($projectId);
        if ($p === null || ! $this->projects->sees((string) $user->getKey(), $p)) {
            return __(self::NOT_FOUND);
        }
        if (! $this->projects->manages($user, $p)) {
            return __(self::MANAGERS_ONLY);
        }
        $item = $this->takesItem((string) $p->id, $takesId);
        if ($item === null) {
            return __('That list of repeated lines is not in this project.');
        }
        $doc = $this->readTakes($p, $item);
        if ($doc === null) {
            return __('The list of repeated lines cannot be read from the media folder.');
        }
        $known = array_flip(array_map(fn ($s) => (int) ($s['i'] ?? -1), $doc['segments'] ?? []));
        $clean = [];
        foreach ($removals as $n) {
            if (! is_numeric($n) || ! isset($known[(int) $n])) {
                return __('One of the chosen lines is not in this list.');
            }
            $clean[(int) $n] = true;
        }
        $clean = array_keys($clean);
        sort($clean);
        $facts = self::facts($item);
        $first = empty($facts['accepted']);
        $facts = array_merge($facts, ['removals' => $clean, 'accepted' => true, 'accepted_by' => (string) $user->getKey(), 'accepted_at' => now()->toIso8601String()]);
        DB::table(ContentProjects::ITEMS)->where('id', $item->id)->update(['facts' => json_encode($facts), 'updated_at' => now()]);
        DB::table(ContentProjects::TABLE)->where('id', $p->id)->update(['updated_at' => now()]);
        if ($first && ! empty($facts['prepare'])) {
            $out = $this->projects->queue($user, (string) $p->id, TrimJob::KEY, ['item_id' => (string) $item->id, 'prepare' => true]);

            return isset($out['error']) ? __('The lines are saved. The trimmed master was not queued: :error', ['error' => $out['error']]) : null;
        }

        return null;
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /** @return array{0: ?object, 1: ?string} the project and null, or null and why the person may not change the recording */
    private function managedRecording(User $user, string $projectId, string $recordingId): array
    {
        $p = $this->projects->find($projectId);
        if ($p === null || ! $this->projects->sees((string) $user->getKey(), $p) || ! Str::isUuid($recordingId)) {
            return [null, __(self::NOT_FOUND)];
        }
        if (! $this->projects->manages($user, $p)) {
            return [null, __(self::MANAGERS_ONLY)];
        }
        $ok = DB::table(ContentProjects::ITEMS)->where('id', $recordingId)->where('project_id', $p->id)->whereIn('kind', self::SOURCES)->whereNull('deleted_at')->exists();

        return $ok ? [$p, null] : [null, __(self::NOT_FOUND)];
    }

    /** @return Collection<int, object> the items of a project, oldest first */
    private function items(string $projectId): Collection
    {
        return DB::table(ContentProjects::ITEMS)->where('project_id', $projectId)->whereNull('deleted_at')
            ->orderBy('created_at')->limit(self::LIMIT)->get();
    }

    /** @return Collection<int, object> the jobs of the raw recording kinds of a project, newest first */
    private function jobs(string $projectId): Collection
    {
        if (! $this->worker->ready()) {
            return collect();
        }

        return DB::table(MediaWorker::TABLE)->where('project_id', $projectId)->whereIn('kind', array_values(self::STAGES))
            ->orderByDesc('created_at')->limit(self::LIMIT)->get();
    }

    private function takesItem(string $projectId, string $takesId): ?object
    {
        return Str::isUuid($takesId)
            ? DB::table(ContentProjects::ITEMS)->where('id', $takesId)->where('project_id', $projectId)->where('kind', 'takes')->whereNull('deleted_at')->first()
            : null;
    }

    /** @return array<string, mixed>|null the list of repeated lines from the owner's folder */
    private function readTakes(object $project, object $item): ?array
    {
        [$ownerKind, $ownerId] = ContentProjects::owner($project);
        $root = $this->folder->root($ownerKind, $ownerId);
        $path = $root !== null ? $this->folder->resolve($root, (string) $item->path) : null;
        if ($path === null || ! is_file($path) || (int) @filesize($path) > Transcript::MAX_BYTES) {
            return null;
        }
        $doc = json_decode((string) @file_get_contents($path), true);

        return is_array($doc) && is_array($doc['segments'] ?? null) ? $doc : null;
    }

    /** @return array<string, mixed> */
    private static function facts(?object $item): array
    {
        $facts = $item?->facts ?? null;

        return is_string($facts) ? (json_decode($facts, true) ?: []) : (is_array($facts) ? $facts : []);
    }

    /**
     * The newest product of each stage before the thumbnails, for one recording.
     *
     * @return array{transcript: ?object, takes: ?object, master: ?object}
     */
    private function chain(Collection $items, string $recordingId): array
    {
        $newest = fn (callable $test) => $items->filter($test)->last();
        $transcript = $newest(fn ($i) => $i->kind === 'transcript' && (string) $i->source_item_id === $recordingId);
        $takes = $transcript === null ? null
            : $newest(fn ($i) => $i->kind === 'takes' && (string) (self::facts($i)['transcript_item_id'] ?? '') === (string) $transcript->id);
        $master = $newest(fn ($i) => $i->kind === 'master' && ! empty(self::facts($i)['trimmed'])
            && (string) (self::facts($i)['recording_item_id'] ?? '') === $recordingId);

        return ['transcript' => $transcript, 'takes' => $takes, 'master' => $master];
    }

    /** The item a later stage reads: the trimmed master when there is one, else the recording. */
    private static function picture(array $chain, string $recordingId): string
    {
        return $chain['master'] !== null ? (string) $chain['master']->id : $recordingId;
    }

    /**
     * The input of the job of one stage, or one plain sentence that says what is needed first.
     *
     * @return array<string, mixed>|string
     */
    private function inputFor(string $stage, array $chain, string $recordingId): array|string
    {
        $t = $chain['transcript'];
        $k = $chain['takes'];
        $m = $chain['master'];

        return match ($stage) {
            'transcript' => ['item_id' => $recordingId],
            'takes' => $t !== null ? ['item_id' => (string) $t->id] : __('Make the transcript first.'),
            'trim' => $k === null ? __('Find the repeated lines first.')
                : (empty(self::facts($k)['accepted']) ? __('Accept the lines to remove first.') : ['item_id' => (string) $k->id]),
            'audio', 'thumbnails' => ['item_id' => self::picture($chain, $recordingId)],
            'captions' => $t === null ? __('Make the transcript first.')
                : ['item_id' => (string) $t->id, 'master_item_id' => ($m !== null && (string) (self::facts($m)['transcript_item_id'] ?? '') === (string) $t->id) ? (string) $m->id : null],
            default => __('That choice does not exist.'),
        };
    }

    /**
     * The item ids a job of this stage may have read for this recording, so its jobs are found.
     *
     * @return list<string>
     */
    private function inputsOf(string $stage, array $chain, string $recordingId): array
    {
        $ids = match ($stage) {
            'transcript' => [$recordingId],
            'takes', 'captions' => [$chain['transcript']?->id],
            'trim' => [$chain['takes']?->id],
            default => [$recordingId, $chain['master']?->id],
        };

        return array_values(array_filter(array_map(fn ($id) => $id === null ? null : (string) $id, $ids)));
    }

    /** @return Collection<int, object> the items one stage made for this recording */
    private function made(string $stage, Collection $items, array $chain, string $recordingId): Collection
    {
        $picture = self::picture($chain, $recordingId);
        $t = $chain['transcript'] !== null ? (string) $chain['transcript']->id : null;

        return match ($stage) {
            'transcript' => $chain['transcript'] !== null ? collect([$chain['transcript']]) : collect(),
            'takes' => $chain['takes'] !== null ? collect([$chain['takes']]) : collect(),
            'trim' => $chain['master'] !== null ? collect([$chain['master']]) : collect(),
            'audio' => $items->filter(fn ($i) => $i->kind === 'audio' && (string) $i->source_item_id === $picture)->slice(-1),
            'captions' => $t === null ? collect()
                : $items->filter(fn ($i) => $i->kind === 'captions' && (string) (self::facts($i)['transcript_item_id'] ?? '') === $t)->slice(-1),
            'thumbnails' => $items->filter(fn ($i) => $i->kind === 'thumbnail' && (string) $i->source_item_id === $picture)
                ->groupBy('job_id')->last() ?? collect(),
            default => collect(),
        };
    }

    /** The newest job of a kind whose input reads one of these items. */
    private function latestJob(Collection $jobs, string $kind, array $ids): ?object
    {
        if ($ids === []) {
            return null;
        }

        return $jobs->first(function ($j) use ($kind, $ids) {
            $input = json_decode((string) $j->input, true) ?: [];

            return $j->kind === $kind && in_array((string) ($input['item_id'] ?? ''), $ids, true);
        });
    }

    /**
     * The state of one stage for the page:
     *   done      its product is made and no newer job is open
     *   queued, running, paused, failed, cancelled   the state of its newest job
     *   review    the list of repeated lines waits for the owner
     *   ready     it can run now
     *   waiting   it needs the product of an earlier stage first
     */
    private function state(string $stage, Collection $made, ?object $job, array $chain, array|string $input): string
    {
        if ($job !== null && in_array($job->state, MediaWorker::OPEN, true)) {
            return (string) $job->state;
        }
        if ($stage === 'takes' && $chain['takes'] !== null && empty(self::facts($chain['takes'])['accepted'])) {
            return 'review';
        }
        if ($made->isNotEmpty()) {
            return 'done';
        }
        if ($job !== null && in_array($job->state, ['failed', 'cancelled'], true)) {
            return (string) $job->state;
        }

        return is_array($input) ? 'ready' : 'waiting';
    }

    /** Is a job of the plan for this recording still open? It reads the recording or a product of it. */
    private function preparing(Collection $jobs, array $ids): bool
    {
        return $jobs->contains(function ($j) use ($ids) {
            $input = json_decode((string) $j->input, true) ?: [];

            return ! empty($input['prepare']) && in_array($j->state, MediaWorker::OPEN, true)
                && in_array((string) ($input['item_id'] ?? ''), $ids, true);
        });
    }

    /** @return list<string> the recording and the products of the plan made from it so far */
    private static function planIds(array $chain, string $recordingId): array
    {
        $ids = [$recordingId];
        foreach (['transcript', 'takes', 'master'] as $k) {
            if ($chain[$k] !== null) {
                $ids[] = (string) $chain[$k]->id;
            }
        }

        return $ids;
    }
}
