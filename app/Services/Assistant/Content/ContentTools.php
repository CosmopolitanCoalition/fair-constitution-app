<?php

namespace App\Services\Assistant\Content;

use App\Models\User;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Media\Board\ContentStages;
use App\Services\Media\Cuts\CutRange;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Recording\RecordingProducts;
use App\Services\Media\Translation\CaptionText;
use App\Services\Media\Translation\CaptionTranslations;
use App\Services\Media\Translation\MediaGlossary;
use App\Services\Media\Translation\TranslationModel;
use App\Services\Media\Worker\Kinds\TranscriptJob;
use App\Services\Media\Worker\Kinds\TranslateTextJob;
use App\Services\Media\Worker\MediaJobKinds;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaPrograms;
use App\Services\Media\Worker\MediaWorker;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane content-tools (W-0640). The assistant tools of the content pipeline.
 *
 *   ctl_cut        start a cut of a master: a clip, a vertical variant, a square variant or a short
 *   ctl_translate  start a translation of a caption file or a transcript into one language
 *   ctl_status     say where each video project stands and how its work goes. Reads only.
 *   ctl_prepare    start "Prepare this recording" on a recording of a project
 *
 * The three tools that start work are of the class that asks first. The assistant reads the
 * values from the person's words or from the tool call, shows them on an approval card, and the
 * job is queued only after the person approves it. Every value is checked again at that moment.
 *
 * Every tool acts as the person. A project is found only among the projects the person sees
 * (ContentProjects::listing, which Audience decides). Work is queued through the same services the
 * project pages use (ContentProjects::queue, CaptionTranslations::queue, RecordingProducts::prepare),
 * so only the owner person, or an officer of the owning organization, starts work, and every rule
 * of those pages holds here too.
 *
 * "This" means the project whose page is in front of the person. With no name and no page, a
 * person with one project means that one.
 */
class ContentTools
{
    public const CUT = 'ctl_cut';

    public const TRANSLATE = 'ctl_translate';

    public const STATUS = 'ctl_status';

    public const PREPARE = 'ctl_prepare';

    /** The tools this class answers for. */
    public const TOOLS = [self::CUT, self::TRANSLATE, self::STATUS, self::PREPARE];

    /** The shape a person names, and the kind of media job that makes it. */
    public const SHAPES = ['clip' => 'cut_clip', 'vertical' => 'cut_vertical', 'square' => 'cut_square', 'short' => 'cut_short'];

    /** A shape named by its two numbers. The words are the list clip_shapes. */
    private const SHAPE_RATIOS = ['9:16' => 'vertical', '1:1' => 'square'];

    /** The values each tool takes, in the order the approval card shows them. */
    private const VALUES = [
        self::CUT => ['project', 'master', 'shape', 'start', 'end', 'crop'],
        self::TRANSLATE => ['project', 'file', 'language'],
        self::STATUS => ['project'],
        self::PREPARE => ['project', 'recording'],
    ];

    /** Words that mean the project in front of the person. */
    private const THIS = 'project_this';

    /** The words the table clip_time_words gives for a unit and for the two ends of a range, the same in every language. */
    private const UNIT = '(seconds?|secs?|minutes?|mins?|hours?)';

    private const FROM = 'from|between';

    private const TO = 'to|until|till';

    /** The most projects the status tool names. */
    private const STATUS_LINES = 12;

    /** The most items of one project a name is looked up in. */
    private const ITEMS = 200;

    public const NOT_READY = 'Video projects are not set up on this box yet.';

    public const WORKER_OFF = 'The media worker is switched off on this box, so no work can start. The box operator switches it on under Box, Media worker.';

    public const NOT_OWNER = 'Only the owner of the project starts work on it. For a project of an organization that is an officer.';

    public const NO_THIS = 'Open the project first, or say its name.';

    private ?bool $published = null;

    public function __construct(
        private readonly ContentProjects $projects,
        private readonly MediaWorker $worker,
        private readonly MediaPrograms $programs,
        private readonly MediaOwnerFolder $folder,
        private readonly TranslationModel $models,
    ) {}

    // ── Before the card ──────────────────────────────────────────────────────────────────────

    /**
     * The values of one tool call that go on to the check and to the approval card. They are read
     * from the values the call gave, then from the person's words (text), then from the page in
     * front. A name that fits exactly one of the person's projects or items becomes that full name.
     * Only the values the tool knows are kept, in a fixed order, each as plain text.
     *
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>|null  $screen  the screen of the request (ScreenContext::current)
     * @return array<string, string>
     */
    public function prepared(string $userId, string $toolId, array $args, ?array $screen = null): array
    {
        $text = trim(self::str($args, 'text'));
        $out = [];
        foreach (self::VALUES[$toolId] ?? [] as $key) {
            $out[$key] = trim((string) preg_replace('/\s+/u', ' ', self::str($args, $key)));
        }
        if ($toolId === self::TRANSLATE && $out['language'] === '') {
            $out['language'] = trim(self::str($args, 'to'));
        }
        try {
            $user = User::query()->find($userId);
            $seen = $user !== null && $this->projects->ready() ? $this->projects->listing($user)['projects'] : [];
        } catch (\Throwable $e) {
            report($e);
            $seen = [];
        }

        // The project: the value given, "this", a name in quotes or in the words, the page in front, then the one project.
        $given = $out['project'] ?? '';
        $saysThis = $text !== '' && CommandWords::current()->holdsRaw('project_says_this', $text);
        $quoted = $text !== '' && preg_match('/["“„«「]([^"”“»」]{2,160})["”“»」]/u', $text, $q) ? trim($q[1]) : '';
        $front = $this->frontProject($seen, $screen);
        $project = null;
        if (self::meansThis($given)) {
            $project = $front;
            $given = $project === null ? 'this' : $given;
        } elseif ($given !== '' || $quoted !== '') {
            $project = self::pick($seen, $given !== '' ? $given : $quoted, 'name')['one'];
            $given = $given !== '' ? $given : $quoted;
        } elseif ($saysThis && $front !== null) {
            $project = $front;
        } elseif ($saysThis && self::frontId($screen) !== null) {
            // The page in front is a project this person does not see. Nothing else is guessed for it.
            $given = 'this';
        } elseif ($text !== '') {
            $project = self::named($seen, $text, 'name');
        }
        if ($project === null && $given === '' && $toolId !== self::STATUS) {
            $project = $front ?? (count($seen) === 1 ? $seen[0] : null);
        }
        $out['project'] = $project !== null ? (string) $project['name'] : $given;
        // The words without the project's name: a name such as "My short film" names no shape, range or crop.
        $words = (string) preg_replace('/["“„«「][^"”“»」]*["”“»」]/u', ' ', $text);
        if ($project !== null && trim((string) $project['name']) !== '') {
            $words = (string) preg_replace('/'.preg_quote((string) $project['name'], '/').'/iu', ' ', $words);
        }

        if ($toolId === self::CUT) {
            $items = $project !== null ? $this->items((string) $project['id'], ['master']) : [];
            $out['master'] = $this->itemName($items, $out['master'], $text);
            $shape = self::shape($out['shape'] !== '' ? $out['shape'] : $words, $out['shape'] === '');
            $out['shape'] = $shape ?? $out['shape'];
            $length = $this->length($items, $out['master']);
            if ($out['start'] === '' && $out['end'] === '' && $text !== '') {
                $range = self::range($words, $length);
                if ($range !== null) {
                    [$out['start'], $out['end']] = [CutRange::label($range[0]), CutRange::label($range[1])];
                }
            } else {
                foreach (['start', 'end'] as $key) {
                    $at = self::timeOf($out[$key]);
                    $out[$key] = $at !== null ? CutRange::label($at) : $out[$key];
                }
            }
            if ($out['crop'] === '' && $text !== '' && $out['shape'] !== 'clip' && ($side = CommandWords::current()->heldValue('clip_sides', CommandWords::norm($words))) !== null) {
                $out['crop'] = $side;
            }
            if ($out['crop'] === '') {
                unset($out['crop']);
            }
        } elseif ($toolId === self::TRANSLATE) {
            $items = $project !== null ? $this->items((string) $project['id'], TranslateTextJob::SOURCE_KINDS) : [];
            $sources = array_values(array_filter($items, fn ($i) => CaptionText::formatOf((string) $i->path) !== null));
            $out['file'] = $this->sourceName($sources, $out['file'], $text);
            $lang = self::language($out['language']) ?? ($out['language'] === '' && $text !== '' ? self::languageIn($text) : null);
            $out['language'] = $lang !== null ? $lang['name'] : $out['language'];
        } elseif ($toolId === self::PREPARE) {
            $items = $project !== null ? $this->items((string) $project['id'], ['recording']) : [];
            $out['recording'] = $this->itemName($items, $out['recording'], $text);
        }
        // Two projects the person sees may share a name. The one meant is then carried by its id as well,
        // so the check before the card and the check after the yes find the same project.
        if ($project !== null && count(array_filter($seen, fn ($r) => self::plain((string) $r['name']) === self::plain((string) $project['name']))) > 1) {
            $out['project_id'] = (string) $project['id'];
        }

        return $out;
    }

    /**
     * What is missing or wrong before the tool can act, as a sentence to say, or null when every
     * value is complete. It is asked before an approval request is filed, and again before the act.
     *
     * @param  array<string, mixed>  $args
     */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
        if ($toolId === self::STATUS) {
            return null;
        }
        try {
            return $this->plan($userId, $toolId, $args)['problem'];
        } catch (\Throwable $e) {
            // A box that lacks a table cannot check the values. Nothing is filed.
            report($e);

            return __(self::NOT_READY);
        }
    }

    // ── The act, after the person approved it ────────────────────────────────────────────────

    /**
     * Runs one tool for the person. AssistantTools calls this with the person of the permit. The
     * tools that start work reach here only after the person approved the card, and every value is
     * checked again now.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args): array
    {
        try {
            if ($toolId === self::STATUS) {
                return $this->status($userId, self::str($args, 'project'), self::str($args, 'project_id'));
            }
            $plan = $this->plan($userId, $toolId, $args);
            if ($plan['problem'] !== null) {
                return ['text' => (string) $plan['problem'], 'data' => []];
            }

            return match ($toolId) {
                self::CUT => $this->startCut($plan),
                self::TRANSLATE => $this->startTranslation($plan),
                self::PREPARE => $this->startPreparation($plan),
                default => ['text' => __('That tool is not built yet.'), 'data' => []],
            };
        } catch (\Throwable $e) {
            // The approved request is answered with a sentence, so it does not stay open with no result.
            report($e);

            return ['text' => __('That did not work. Open the project page and check what was started.'), 'data' => []];
        }
    }

    /** @param array<string, mixed> $plan */
    private function startCut(array $plan): array
    {
        $out = $this->projects->queue($plan['user'], (string) $plan['project']->id, (string) $plan['kind'], $plan['input']);
        if (isset($out['error'])) {
            return ['text' => (string) $out['error'], 'data' => []];
        }
        $what = ['cut_clip' => __('A clip'), 'cut_vertical' => __('A vertical clip'), 'cut_square' => __('A square clip'), 'cut_short' => __('A short')][$plan['kind']] ?? __('A cut');

        return ['text' => __(':what of :name, from :start to :end, is in the queue. Ask "where is my video" to follow it.', ['what' => $what, 'name' => $plan['project']->name, 'start' => CutRange::label((float) $plan['input']['start']), 'end' => CutRange::label((float) $plan['input']['end'])]), 'data' => ['job_id' => (string) $out['id']]];
    }

    /** @param array<string, mixed> $plan */
    private function startTranslation(array $plan): array
    {
        $out = app(CaptionTranslations::class)->queue($plan['user'], (string) $plan['project']->id, (string) $plan['item']->id, (string) $plan['lang']['code'], null);
        if (isset($out['error'])) {
            return ['text' => (string) $out['error'], 'data' => []];
        }

        return ['text' => __('The translation of :name into :name_2 is in the queue. It is marked machine translated until you review it.', ['name' => $plan['item']->name, 'name_2' => $plan['lang']['name']]),
            'data' => ['job_id' => (string) $out['id']]];
    }

    /** @param array<string, mixed> $plan */
    private function startPreparation(array $plan): array
    {
        $problem = app(RecordingProducts::class)->prepare($plan['user'], (string) $plan['project']->id, (string) $plan['item']->id, 'auto');
        if ($problem !== null) {
            return ['text' => $problem, 'data' => []];
        }

        return ['text' => __('Preparing :name. The transcript comes first. The plan waits for you when the list of repeated lines is ready.', ['name' => $plan['item']->name]), 'data' => []];
    }

    // ── The check ────────────────────────────────────────────────────────────────────────────

    /**
     * The checked values of one tool call that starts work: the project, the item and the job
     * input, or the sentence that says what is missing. Nothing is changed here.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>  always has "problem": a sentence, or null when the work can start
     */
    private function plan(string $userId, string $toolId, array $args): array
    {
        if (! $this->projects->ready() || ! $this->worker->ready()) {
            return ['problem' => __(self::NOT_READY)];
        }
        $user = User::query()->find($userId);
        if ($user === null) {
            return ['problem' => __('That is not available yet.')];
        }
        [$row, $problem] = $this->exactProject($user, self::str($args, 'project'), self::str($args, 'project_id'));
        if ($problem !== null) {
            return ['problem' => $problem];
        }
        $project = $this->projects->find((string) $row['id']);
        if ($project === null) {
            return ['problem' => __('That project was not found.')];
        }
        if (! $this->projects->manages($user, $project)) {
            return ['problem' => __(self::NOT_OWNER)];
        }
        if ($project->status !== 'active') {
            return ['problem' => __('Bring the project back from the archive first.')];
        }
        if (! $this->worker->on()) {
            return ['problem' => __(self::WORKER_OFF)];
        }
        [$ownerKind, $ownerId] = ContentProjects::owner($project);
        if ($this->folder->root($ownerKind, $ownerId) === null) {
            return ['problem' => $ownerKind === MediaOwnerFolder::PERSON
                ? __('Connect your media folder first. The files of a project are kept there.')
                : __('The files folder of the organization cannot be used on this box.')];
        }
        $base = ['problem' => null, 'user' => $user, 'project' => $project];

        return match ($toolId) {
            self::CUT => $this->cutPlan($base, $args),
            self::TRANSLATE => $this->translationPlan($base, $args, $ownerKind, $ownerId, $userId),
            self::PREPARE => $this->preparationPlan($base, $args),
            default => ['problem' => __('That tool is not built yet.')],
        };
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function cutPlan(array $base, array $args): array
    {
        $p = $base['project'];
        $masters = $this->items((string) $p->id, ['master']);
        [$master, $problem] = self::exactItem($masters, self::str($args, 'master'),
            __(':name has no master yet. Prepare the recording first, or make a master on the project page.', ['name' => $p->name]),
            __('Which master? The masters of :name: :masters.', ['name' => $p->name, 'masters' => self::listed($masters)]),
            __('That master is not in :name. The masters: :masters.', ['name' => $p->name, 'masters' => self::listed($masters)]));
        if ($problem !== null) {
            return ['problem' => $problem];
        }
        $shape = self::shape(self::str($args, 'shape'), false);
        if ($shape === null) {
            return ['problem' => __('Say the shape: clip, vertical, square or short.')];
        }
        $start = self::timeOf(self::str($args, 'start'));
        $end = self::timeOf(self::str($args, 'end'));
        if ($start === null || $end === null) {
            return ['problem' => __('Say the part to cut. For example: the first minute, or from 1:00 to 1:30.')];
        }
        $kind = self::SHAPES[$shape];
        $input = ['item_id' => (string) $master->id, 'start' => $start, 'end' => $end];
        if (trim(self::str($args, 'crop')) !== '') {
            $input['crop'] = trim(self::str($args, 'crop'));
        }
        if (($problem = $this->kindProblem($kind, $input, (string) $p->id)) !== null) {
            return ['problem' => $problem];
        }

        return $base + ['kind' => $kind, 'input' => $input, 'item' => $master];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function translationPlan(array $base, array $args, string $ownerKind, string $ownerId, string $userId): array
    {
        $p = $base['project'];
        if ($this->models->forOwner($ownerKind, $ownerId, $userId) === null) {
            return ['problem' => TranslationModel::missing($ownerKind)];
        }
        $sources = array_values(array_filter($this->items((string) $p->id, TranslateTextJob::SOURCE_KINDS), fn ($i) => CaptionText::formatOf((string) $i->path) !== null));
        [$item, $problem] = self::exactItem($sources, self::str($args, 'file'),
            __(':name has no caption file or transcript yet. Prepare the recording, or add a caption file on the project page.', ['name' => $p->name]),
            __('Which file? The caption files and transcripts of :name: :sources.', ['name' => $p->name, 'sources' => self::listed($sources)]),
            __('That file is not in :name. The caption files and transcripts: :sources.', ['name' => $p->name, 'sources' => self::listed($sources)]));
        if ($problem !== null) {
            return ['problem' => $problem];
        }
        $lang = self::language(self::str($args, 'language'));
        if ($lang === null) {
            return ['problem' => __('Say the language to translate into. For example: translate the captions to Spanish.')];
        }
        if (($problem = $this->kindProblem('translate_text', ['item_id' => (string) $item->id, 'to' => $lang['code']], (string) $p->id)) !== null) {
            return ['problem' => $problem];
        }

        return $base + ['item' => $item, 'lang' => $lang];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function preparationPlan(array $base, array $args): array
    {
        $p = $base['project'];
        $recordings = $this->items((string) $p->id, ['recording']);
        [$item, $problem] = self::exactItem($recordings, self::str($args, 'recording'),
            __(':name has no recording yet. Add one on the project page.', ['name' => $p->name]),
            __('Which recording? The recordings of :name: :recordings.', ['name' => $p->name, 'recordings' => self::listed($recordings)]),
            __('That recording is not in :name. The recordings: :recordings.', ['name' => $p->name, 'recordings' => self::listed($recordings)]));
        if ($problem !== null) {
            return ['problem' => $problem];
        }
        if (($problem = $this->kindProblem(TranscriptJob::KEY, ['item_id' => (string) $item->id, 'lang' => 'auto', 'prepare' => true], (string) $p->id)) !== null) {
            return ['problem' => $problem];
        }

        return $base + ['item' => $item];
    }

    /**
     * Why the worker would refuse this job, or null: a program missing on this box, or a value the
     * kind of job refuses. The kind's own check reads only.
     *
     * @param  array<string, mixed>  $input
     */
    private function kindProblem(string $kind, array $input, string $projectId): ?string
    {
        $made = MediaJobKinds::make($kind);
        if ($made === null) {
            return __('That kind of work is not known on this box.');
        }
        $missing = $this->programs->missingFor($made);
        if ($missing !== []) {
            return __('This box does not have the program :missing. The box operator adds it first.', ['missing' => ReaderLanguage::list($missing)]);
        }
        $clean = $made->prepare($input, $projectId);

        return is_string($clean) ? $clean : null;
    }

    // ── Where is my video ────────────────────────────────────────────────────────────────────

    /**
     * One plain sentence for each project the person sees, or for the one project named: its stage
     * and the work in progress with its step count and the time left. Reads only.
     *
     * The read is a bounded set of queries whatever the number of projects: the projects, the item
     * kinds of all of them in one grouped query, and their jobs in one query.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function status(string $userId, string $given = '', string $givenId = ''): array
    {
        if (! $this->projects->ready()) {
            return ['text' => __(self::NOT_READY), 'data' => []];
        }
        $user = User::query()->find($userId);
        if ($user === null) {
            return ['text' => __('That is not available yet.'), 'data' => []];
        }
        $given = trim($given);
        if ($given !== '') {
            [$row, $problem] = $this->exactProject($user, $given, $givenId);
            if ($problem !== null) {
                return ['text' => $problem, 'data' => []];
            }
            $rows = [$row];
        } else {
            $rows = $this->projects->listing($user)['projects'];
        }
        if ($rows === []) {
            return ['text' => __('You have no video projects yet. Make one on the Content page.'), 'data' => ['projects' => []]];
        }
        $more = max(0, count($rows) - self::STATUS_LINES);
        $rows = array_slice($rows, 0, self::STATUS_LINES);
        $ids = array_map(fn ($r) => (string) $r['id'], $rows);

        $kinds = [];
        foreach (DB::table(ContentProjects::ITEMS)->whereIn('project_id', $ids)->whereNull('deleted_at')
            ->select('project_id', 'kind', DB::raw('COUNT(*) as n'))->groupBy('project_id', 'kind')->get() as $g) {
            $kinds[(string) $g->project_id][] = (string) $g->kind;
        }
        $published = [];
        if ($this->hasPublished()) {
            $published = DB::table(ContentProjects::TABLE)->whereIn('id', $ids)->whereNotNull('published_at')->pluck('published_at', 'id')->all();
        }
        $jobs = [];
        $waiting = false;
        if ($this->worker->ready()) {
            // The newest jobs of these projects. A project shows its open job, else its newest job when that failed.
            $found = DB::table(MediaWorker::TABLE)->whereIn('project_id', $ids)->orderByDesc('created_at')->limit(self::STATUS_LINES * 20)->get();
            foreach ($found as $j) {
                $pid = (string) $j->project_id;
                $open = in_array((string) $j->state, MediaWorker::OPEN, true);
                $waiting = $waiting || $open;
                if (! isset($jobs[$pid])) {
                    $jobs[$pid] = $j;
                } elseif ($open && $this->rank($j) < $this->rank($jobs[$pid])) {
                    $jobs[$pid] = $j;
                }
            }
        }

        $lines = [];
        $data = [];
        foreach ($rows as $r) {
            $pid = (string) $r['id'];
            $stage = ContentStages::derive($kinds[$pid] ?? [], $published[$pid] ?? null);
            $job = $jobs[$pid] ?? null;
            if ($job !== null && ! in_array((string) $job->state, MediaWorker::OPEN, true) && (string) $job->state !== 'failed') {
                $job = null;
            }
            $view = $job !== null ? $this->worker->view($job) : null;
            $lines[] = '- '.self::jobWords(self::stageWords((string) $r['name'], $stage), $view);
            $data[] = ['id' => $pid, 'name' => (string) $r['name'], 'stage' => $stage, 'job' => $view === null ? null
                : ['kind' => $view['kind'], 'label' => $view['label'], 'state' => $view['state'], 'progress' => $view['progress']]];
        }
        $text = implode("\n", $lines);
        if ($more > 0) {
            $text .= "\n".__('And :more more on the Content page.', ['more' => $more]);
        }
        if ($waiting && $this->worker->ready() && ! $this->worker->on()) {
            $text .= "\n".__('The media worker is switched off on this box, so no work moves until the box operator switches it on.');
        }

        return ['text' => $text, 'data' => ['projects' => $data]];
    }

    /** The order a project prefers its open jobs in: a running job first, then a stopped one, then a waiting one. */
    private function rank(object $job): int
    {
        $at = array_search((string) $job->state, ['running', 'paused', 'queued'], true);

        return $at === false ? 9 : (int) $at;
    }

    private static function stageWords(string $name, string $stage): string
    {
        return match ($stage) {
            'published' => __(':name is published', ['name' => $name]),
            'translated' => __(':name is at the translated captions stage', ['name' => $name]),
            'captions' => __(':name is at the captions stage', ['name' => $name]),
            'cut' => __(':name is at the cut stage', ['name' => $name]),
            default => __(':name is at the recording stage', ['name' => $name]),
        };
    }

    /**
     * The whole line: where the project stands ($stage), and what its work does.
     *
     * @param array<string, mixed>|null $view one job as MediaWorker::view gives it
     */
    private static function jobWords(string $stage, ?array $view): string
    {
        $idle = __(':stage, and no work is running.', ['stage' => $stage]);
        if ($view === null) {
            return $idle;
        }
        $p = $view['progress'];
        $facts = ['stage' => $stage, 'label' => mb_strtolower((string) $view['label']), 'done' => $p['steps_done'], 'total' => $p['steps_total']];

        return match ((string) $view['state']) {
            'running' => __(':stage, and the work ":label" is running: step :done of :total, :percent percent done, :left.', $facts + ['percent' => $p['percent'],
                'left' => $p['left_seconds'] !== null ? self::timeLeft((int) $p['left_seconds']) : __('the time left is not known yet')]),
            'paused' => __(':stage, and the work ":label" is stopped at step :done of :total.', $facts),
            'queued' => __(':stage, and the work ":label" waits for a free place.', $facts),
            'failed' => __(':stage, and the work ":label" failed: :error.', $facts + ['error' => rtrim((string) ($view['error'] ?? __('no reason was kept')), '.')]),
            default => $idle,
        };
    }

    /** The measured time left, for a person to hear. */
    private static function timeLeft(int $seconds): string
    {
        if ($seconds < 60) {
            return __('less than a minute left');
        }
        if ($seconds < 5400) {
            $minutes = max(1, (int) round($seconds / 60));

            return trans_choice('{1} about :count minute left|[2,*] about :count minutes left', $minutes, ['count' => $minutes]);
        }

        return trans_choice('{1} about :count hour left|[2,*] about :count hours left', round($seconds / 3600, 1), ['count' => round($seconds / 3600, 1)]);
    }

    private function hasPublished(): bool
    {
        return $this->published ??= Schema::hasColumn(ContentProjects::TABLE, 'published_at');
    }

    // ── Projects and items ───────────────────────────────────────────────────────────────────

    /**
     * The one project the given full name stands for, among the projects the person sees, or the
     * sentence to say. With no name, the person's one project. $id tells apart projects that share
     * the name; it counts only for a project the person sees that has that name.
     *
     * @return array{0: ?array<string, mixed>, 1: ?string}
     */
    private function exactProject(User $user, string $given, string $id = ''): array
    {
        $seen = $this->projects->listing($user)['projects'];
        $given = trim($given);
        if (self::meansThis($given)) {
            return [null, __(self::NO_THIS)];
        }
        if ($given === '') {
            if (count($seen) === 1) {
                return [$seen[0], null];
            }

            return [null, $seen === [] ? __('You have no video projects yet. Make one on the Content page.') : __('Which project? Your projects: :seen.', ['seen' => self::listed($seen, 'name')])];
        }
        $hits = array_values(array_filter($seen, fn ($r) => self::plain((string) $r['name']) === self::plain($given)));
        if (count($hits) === 1) {
            return [$hits[0], null];
        }
        if ($id !== '' && Str::isUuid($id)) {
            foreach ($hits as $r) {
                if (strtolower((string) $r['id']) === strtolower($id)) {
                    return [$r, null];
                }
            }
        }
        if (count($hits) > 1) {
            return [null, __('More than one of your projects is called :name. Open the one you mean and say this.', ['name' => $hits[0]['name']])];
        }

        return [null, __('I do not find a project called ":given" among the projects you see.', ['given' => mb_substr($given, 0, 80)])];
    }

    /**
     * The project whose page is in front of the person, when the person sees it.
     *
     * @param  list<array<string, mixed>>  $seen
     * @param  array<string, mixed>|null  $screen
     * @return array<string, mixed>|null
     */
    private function frontProject(array $seen, ?array $screen): ?array
    {
        $id = self::frontId($screen);
        if ($id === null) {
            return null;
        }
        foreach ($seen as $r) {
            if (strtolower((string) $r['id']) === $id) {
                return $r;
            }
        }

        return null;
    }

    /**
     * The id of the project whose page the screen shows, or null.
     *
     * @param  array<string, mixed>|null  $screen
     */
    private static function frontId(?array $screen): ?string
    {
        $path = is_array($screen) && is_string($screen['path'] ?? null) ? $screen['path'] : '';
        if (! preg_match('#^/workspace/content/([0-9a-fA-F-]{36})(?:[/?\#]|$)#', $path, $m) || ! Str::isUuid($m[1])) {
            return null;
        }

        return strtolower($m[1]);
    }

    /**
     * The items of some kinds of one project, newest first.
     *
     * @param  list<string>  $kinds
     * @return list<object>
     */
    private function items(string $projectId, array $kinds): array
    {
        return DB::table(ContentProjects::ITEMS)->where('project_id', $projectId)->whereIn('kind', $kinds)->whereNull('deleted_at')
            ->orderByDesc('created_at')->limit(self::ITEMS)->get(['id', 'kind', 'name', 'path', 'lang', 'facts', 'created_at'])->all();
    }

    /**
     * The full name of the item meant: the name given, a name in the words, else the newest item.
     *
     * @param  list<object>  $items  newest first
     */
    private function itemName(array $items, string $given, string $text): string
    {
        if ($given !== '') {
            $one = self::pick(array_map(fn ($i) => ['name' => (string) $i->name], $items), $given, 'name')['one'];

            return $one !== null ? (string) $one['name'] : $given;
        }
        $named = $text !== '' ? self::named(array_map(fn ($i) => ['name' => (string) $i->name], $items), $text, 'name') : null;

        return $named !== null ? (string) $named['name'] : (isset($items[0]) ? (string) $items[0]->name : '');
    }

    /**
     * The full name of the file to translate: the name given, a name in the words, the newest
     * transcript when the words say transcript, else the newest caption file.
     *
     * @param  list<object>  $sources  newest first
     */
    private function sourceName(array $sources, string $given, string $text): string
    {
        if ($given !== '' || ($text !== '' && self::named(array_map(fn ($i) => ['name' => (string) $i->name], $sources), $text, 'name') !== null)) {
            return $this->itemName($sources, $given, $text);
        }
        $want = $text !== '' && CommandWords::current()->holdsRaw('project_transcript', $text) ? 'transcript' : 'captions';
        foreach ([$want, $want === 'captions' ? 'transcript' : 'captions'] as $kind) {
            foreach ($sources as $s) {
                if ($s->kind === $kind) {
                    return (string) $s->name;
                }
            }
        }

        return '';
    }

    /** The length of a master in seconds, when its facts know it. */
    private function length(array $masters, string $name): ?float
    {
        foreach ($masters as $m) {
            if ((string) $m->name === $name) {
                $facts = json_decode((string) ($m->facts ?? ''), true);

                return is_array($facts) && is_numeric($facts['seconds'] ?? null) ? (float) $facts['seconds'] : null;
            }
        }

        return null;
    }

    /**
     * The one item a full name stands for, or the sentence to say. With no name, the newest item.
     *
     * @param  list<object>  $items  newest first
     * @return array{0: ?object, 1: ?string}
     */
    private static function exactItem(array $items, string $given, string $none, string $which, string $notFound): array
    {
        if ($items === []) {
            return [null, $none];
        }
        $given = trim($given);
        if ($given === '') {
            return [$items[0], null];
        }
        $hits = array_values(array_filter($items, fn ($i) => self::plain((string) $i->name) === self::plain($given)));
        if (count($hits) === 1) {
            return [$hits[0], null];
        }

        return [null, count($hits) > 1 ? $which : $notFound];
    }

    // ── Words ────────────────────────────────────────────────────────────────────────────────

    /** True when the words mean the project in front of the person. */
    private static function meansThis(string $given): bool
    {
        return CommandWords::current()->isEither(self::THIS, self::plain($given));
    }

    /** The shape the words name, or null. With $default, words that name no shape mean a clip. */
    public static function shape(string $words, bool $default): ?string
    {
        $plain = self::plain($words);
        if (isset(self::SHAPES[$plain])) {
            return $plain;
        }
        $lex = CommandWords::current();
        $named = self::SHAPE_RATIOS[$plain] ?? $lex->valueEither('clip_shapes', $plain) ?? $lex->valueEither('clip_shapes_alone', $plain) ?? $lex->valueEither('clip_shapes_alone', CommandWords::norm($words));
        if ($named !== null) {
            return $named;
        }
        // A short is named first: "a short vertical clip" is a short, which is vertical unless asked otherwise.
        foreach (['short', 'vertical', 'square', 'clip'] as $shape) {
            foreach ([...$lex->wordsFor('clip_shapes', $shape), ...($shape === 'vertical' ? ['9:16'] : [])] as $word) {
                if (CommandWords::foundAt($word, $plain) !== null) {
                    return $shape;
                }
            }
        }

        return $default ? 'clip' : null;
    }

    /**
     * The part of a master the words name, as [start, end] in seconds, or null. The words may say
     * "the first minute", "the first 30 seconds", "the last two minutes" (when the length is
     * known), or "from 1:00 to 1:30". Another language may put the number or the unit first:
     * "los 30 primeros segundos", "los 30 segundos finales", "desde el segundo 10 hasta el 40".
     *
     * @return array{0: float, 1: float}|null
     */
    public static function range(string $text, ?float $length = null): ?array
    {
        // A hyphen between two words is a space: "demi-minute", "half-minute".
        $text = (string) preg_replace('/(?<=\p{L})-(?=\p{L})/u', ' ', $text);
        // The words of the person's language become the words of the two patterns below, the same in every language.
        // Outside English the number words come first: the word "y" of "cuarenta y cinco" is also the word for "and".
        $t = CommandWords::current()->locale === 'en' ? mb_strtolower($text) : CommandWords::current()->canonical('clip_numbers', mb_strtolower($text));
        $t = CommandWords::current()->canonicalEither('clip_time_words', $t);
        $words = array_map('strval', array_keys(CommandWords::current()->table('clip_numbers') + CommandWords::for('en')->table('clip_numbers')));
        usort($words, fn ($a, $b) => strlen($b) <=> strlen($a));
        $num = '(\d+(?:[.,]\d+)?|'.implode('|', array_map(fn ($w) => preg_quote($w, '/'), $words)).')';
        $unit = self::UNIT;
        if (CommandWords::current()->locale !== 'en') {
            // The number before the word, and the word after the unit, go in the order of the pattern below.
            $t = (string) preg_replace('/(?<![\p{L}\p{M}\p{N}:.,])'.$num.'\s+(first|last)\s+'.$unit.'\b/u', '$2 $1 $3', $t, 1);
            $t = (string) preg_replace('/(?<![\p{L}\p{M}\p{N}:.,])(?:'.$num.'\s+)?'.$unit.'\s+(first|last)(?!\s+(?:'.$num.'|'.$unit.'))\b/u', '$3 $1 $2', $t, 1);
        }
        if (preg_match('/\b(first|opening|last|final)\s+(?:'.$num.'\s+)?'.$unit.'\b/u', $t, $m)) {
            $n = ($m[2] ?? '') !== '' ? self::count($m[2]) : 1.0;
            $span = $n * self::unit($m[3]);
            if ($span <= 0) {
                return null;
            }
            if (in_array($m[1], ['first', 'opening'], true)) {
                return [0.0, round($span, 3)];
            }

            return $length === null ? null : [round(max(0.0, $length - $span), 3), round($length, 3)];
        }
        // A unit before its number: "from minute 1 to 2" is 1 minute to 2 minutes. The end takes the unit of the start when it has none of its own.
        $at = '(\d{1,3}(?::\d{1,2}){0,2}(?:[.,]\d{1,3})?)(?![\d:])';
        $t = (string) preg_replace_callback('/\b('.self::FROM.')\s+'.$unit.'\s+'.$at.'\s*('.self::TO.'|and|-)\s*(?:'.$unit.'\s+)?'.$at.'(?:\s*(?:'.$unit.'|([sm]))\b)?/u',
            fn (array $m) => $m[1].' '.$m[3].' '.$m[2].' '.$m[4].' '.$m[6].' '.(($m[5] !== '' ? $m[5] : ($m[7] ?? '')) ?: (($m[8] ?? '') ?: $m[2])).' ', $t);
        $time = '(\d{1,3}(?::\d{1,2}){0,2}(?:[.,]\d{1,3})?)\s*(seconds?|secs?|s|minutes?|mins?|m)?';
        if (preg_match('/\b(?:'.self::FROM.')\s+'.$time.'\s*(?:'.self::TO.'|and|-)\s*'.$time.'(?![\p{L}\p{N}])/u', $t, $m)
            || (preg_match('/\b'.$time.'\s*(?:'.self::TO.'|-)\s*'.$time.'(?![\p{L}\p{N}])/u', $t, $m) && (str_contains($m[1], ':') || str_contains($m[3] ?? '', ':')))) {
            $start = self::timeOf($m[1].' '.($m[2] ?? ''));
            $end = self::timeOf(($m[3] ?? '').' '.($m[4] ?? ''));

            return $start !== null && $end !== null ? [$start, $end] : null;
        }

        return null;
    }

    /** A time as seconds: "75", "1:15", "75 seconds", "2 minutes" or "1.5 min". Null when it cannot be read. */
    public static function timeOf(string $value): ?float
    {
        $v = trim(CommandWords::current()->canonicalEither('clip_time_words', mb_strtolower(trim($value))));
        if ($v === '') {
            return null;
        }
        // "minute 2" is 2 minutes.
        $v = (string) preg_replace('/^'.self::UNIT.'\s+(\d\S*)$/u', '$2 $1', $v);
        if (! preg_match('/^(\d{1,3}(?::\d{1,2}){0,2}(?:[.,]\d{1,3})?|\d+(?:[.,]\d+)?)\s*(seconds?|secs?|s|minutes?|mins?|m|hours?|h)?$/u', $v, $m)) {
            return null;
        }
        $at = CutRange::seconds($m[1]);
        if ($at === null) {
            return null;
        }
        if (! str_contains($m[1], ':') && ($m[2] ?? '') !== '') {
            $at *= self::unit($m[2]);
        }

        return round($at, 3);
    }

    private static function count(string $word): float
    {
        return is_numeric(str_replace(',', '.', $word)) ? (float) str_replace(',', '.', $word) : (float) (CommandWords::current()->valueEither('clip_numbers', $word) ?? 0);
    }

    private static function unit(string $unit): float
    {
        return match (true) {
            str_starts_with($unit, 'h') => 3600.0,
            str_starts_with($unit, 'm') => 60.0,
            default => 1.0,
        };
    }

    /**
     * The language a name or a code stands for: ['code' => 'es', 'name' => 'Spanish'], or null.
     * The names are the languages of this node's locale list. A code that is not in the list is
     * kept as it is, so a person can still name any language by its code.
     *
     * @return array{code: string, name: string}|null
     */
    public static function language(string $given): ?array
    {
        $want = self::plain(trim($given, " \t\n\r.!?"));
        if ($want === '') {
            return null;
        }
        $all = (array) config('locales.locales', []);
        foreach ($all as $code => $row) {
            if ($want === strtolower((string) $code)) {
                return ['code' => (string) MediaGlossary::lang((string) $code), 'name' => (string) ($row['name'] ?? $code)];
            }
        }
        foreach ($all as $code => $row) {
            $name = self::plain((string) ($row['name'] ?? ''));
            $short = trim((string) preg_replace('/\s*\(.*\)$/u', '', $name));
            if ($name !== '' && in_array($want, [$name, $short, self::plain((string) ($row['endonym'] ?? '')), ...self::namesHere((string) $code)], true) && MediaGlossary::lang((string) $code) !== null) {
                return ['code' => (string) MediaGlossary::lang((string) $code), 'name' => (string) $row['name']];
            }
        }
        $code = MediaGlossary::lang($want);

        return $code !== null ? ['code' => $code, 'name' => $code] : null;
    }

    /**
     * The names of a language in the language of the person ("francés" for fr in Spanish). None in
     * English, where the locale list holds the name.
     *
     * @return list<string>
     */
    private static function namesHere(string $code): array
    {
        $here = app()->getLocale();
        if ($here === 'en' || ! class_exists(\Locale::class)) {
            return [];
        }
        $names = array_map(fn ($n) => self::plain((string) $n), [\Locale::getDisplayName($code, $here), \Locale::getDisplayLanguage($code, $here)]);

        return array_values(array_filter(array_unique($names), fn ($n) => $n !== '' && $n !== mb_strtolower($code)));
    }

    /**
     * The language named in a sentence: the longest language name after the last "to" or "into",
     * else anywhere in the words. A bare code is not read from a sentence.
     *
     * @return array{code: string, name: string}|null
     */
    public static function languageIn(string $text): ?array
    {
        $plain = ' '.self::plain((string) preg_replace('/[^\p{L}\p{M}\p{N}\s()-]/u', ' ', $text)).' ';
        $lex = CommandWords::current();
        $gap = CommandWords::SPACE_AFTER;
        $tail = preg_match('/.*'.$gap.$lex->part('translate_into').$gap.'(.+)$/u', $plain, $m) ? ' '.trim($m[1]).' ' : null;
        // "Traduis en français les sous-titres en anglais": the language right after the verb is the one that is asked for.
        $verbs = array_unique(array_map(fn ($p) => preg_quote((string) strtok($p, ' '), '/'), $lex->words('tool_ctl_translate')));
        if ($verbs !== [] && preg_match('/'.$gap.'(?:'.implode('|', $verbs).')'.$gap.$lex->part('translate_into').$gap.'((?:(?!'.$gap.$lex->part('translate_into').$gap.').)+)/u', $plain, $m)) {
            $tail = ' '.trim($m[1]).' ';
        }
        foreach (array_filter([$tail, $plain]) as $where) {
            $best = null;
            foreach ((array) config('locales.locales', []) as $code => $row) {
                $name = self::plain((string) ($row['name'] ?? ''));
                foreach (array_unique([$name, trim((string) preg_replace('/\s*\(.*\)$/u', '', $name)), ...self::namesHere((string) $code)]) as $n) {
                    if ($n !== '' && \App\Services\Flows\Spoken\SpokenScript::holds($where, $n) && ($best === null || mb_strlen($n) > mb_strlen($best[0])) && MediaGlossary::lang((string) $code) !== null) {
                        $best = [$n, ['code' => (string) MediaGlossary::lang((string) $code), 'name' => (string) $row['name']]];
                    }
                }
            }
            if ($best !== null) {
                return $best[1];
            }
        }

        return null;
    }

    /**
     * The row whose name stands in the words, as whole words. The longest name wins. Null when no
     * name, or more than one row with the longest name, stands there.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private static function named(array $rows, string $text, string $key): ?array
    {
        $plain = ' '.self::plain((string) preg_replace('/[^\p{L}\p{M}\p{N}\s]/u', ' ', $text)).' ';
        $best = [];
        $size = 0;
        foreach ($rows as $r) {
            $n = self::plain((string) preg_replace('/[^\p{L}\p{M}\p{N}\s]/u', ' ', (string) $r[$key]));
            if (mb_strlen($n) < 2 || ! \App\Services\Flows\Spoken\SpokenScript::holds($plain, $n)) {
                continue;
            }
            if (mb_strlen($n) > $size) {
                [$best, $size] = [[$r], mb_strlen($n)];
            } elseif (mb_strlen($n) === $size) {
                $best[] = $r;
            }
        }

        return count($best) === 1 ? $best[0] : null;
    }

    /**
     * The rows a given name fits. A full name wins over a name that is only a part of one.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{one: ?array<string, mixed>, many: int}
     */
    private static function pick(array $rows, string $given, string $key): array
    {
        $want = self::plain($given);
        if ($want === '') {
            return ['one' => null, 'many' => 0];
        }
        $hits = array_values(array_filter($rows, fn ($r) => self::plain((string) $r[$key]) === $want));
        if ($hits === []) {
            $hits = array_values(array_filter($rows, fn ($r) => str_contains(self::plain((string) $r[$key]), $want)));
        }

        return ['one' => count($hits) === 1 ? $hits[0] : null, 'many' => count($hits)];
    }

    /** The first names of a list, for a sentence. Rows are arrays or objects with a name. */
    private static function listed(array $rows, string $key = 'name'): string
    {
        $names = array_map(fn ($r) => (string) (is_array($r) ? $r[$key] : $r->{$key}), array_slice($rows, 0, 8));

        $list = ReaderLanguage::list($names);

        return count($rows) > 8 ? __(':list and more', ['list' => $list]) : $list;
    }

    /** Lower case, one space between words. */
    private static function plain(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($s)));
    }

    /** One value of a tool call as text. A value that is not text or a number reads as empty. */
    private static function str(array $args, string $key): string
    {
        return is_scalar($args[$key] ?? null) ? (string) $args[$key] : '';
    }
}
