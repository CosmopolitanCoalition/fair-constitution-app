<?php

namespace App\Services\Media\Decks;

use App\Models\User;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Translation\TranslationModel;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Publishing\OrgPublishing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane deck-factory (W-0646). Pitch decks of a content project.
 *
 * A deck is one item of a content project (kind "deck" in media_project_items). Its slides are
 * rows of media_deck_slides in their order. Each slide has a layout from a small fixed set, a
 * heading, body text, an optional picture from the owner's media folder, and speaker notes.
 *
 * Build from a concept: the person writes a few lines. With a model connection of their own
 * (TranslationModel finds it, the same rail the translation lane uses) the model returns a first
 * draft of six slides: the title, the problem, the answer, how it works, who it is for, and the
 * ask. DeckShape checks the answer and refuses any other shape. With no model connection, or when
 * the person chooses so, a template deck with the same six slides is made. It places the concept
 * text and invents nothing.
 *
 * Who sees a deck: whoever sees its project (ContentProjects::sees, through Audience).
 * Who changes a deck: the owner person of the project, or for an organization's project its agent or a
 * member with the publishing task (OrgPublishing, lane post-org-join).
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class Decks
{
    public const KIND = 'deck';

    public const SLIDES = 'media_deck_slides';

    /** The layouts a slide may have. */
    public const LAYOUTS = ['title', 'statement', 'two_columns', 'picture_text', 'numbers', 'ask'];

    /** The headings of the template deck, by role. The title slide takes the title of the deck. */
    public const TEMPLATE_HEADINGS = [
        'problem' => 'The problem',
        'answer' => 'Our answer',
        'how' => 'How it works',
        'audience' => 'Who it is for',
        'ask' => 'The ask',
    ];

    /** The picture files a slide may show, with their content type. */
    public const PICTURE_TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'];

    public const MAX_SLIDES = 60;

    public const CONCEPT_MAX = 2000;

    public const TEXT_MAX = 4000;

    /** The most entries read from one folder when a picture is chosen. */
    private const FOLDER_ENTRIES = 500;

    public const REFUSED = 'The model answer did not have the shape of a deck, so it was refused. Nothing was saved.';

    public const NO_ANSWER = 'The model did not answer. Nothing was saved. Try again, or build the deck without the model.';

    private const NOT_FOUND = 'That deck was not found.';

    private const MANAGERS_ONLY = 'Only the owner of the project changes its decks. For an organization that is an officer.';

    private ?bool $ready = null;

    public function __construct(
        private readonly ContentProjects $projects,
        private readonly MediaOwnerFolder $folder,
        private readonly TranslationModel $models,
        private readonly DeckDrafter $drafter,
        private readonly DeckPdfWriter $pdf,
    ) {}

    public function ready(): bool
    {
        return $this->ready ??= $this->projects->ready() && Schema::hasTable(self::SLIDES);
    }

    // ── Reading ──────────────────────────────────────────────────────────────────────────────

    /**
     * The decks of one project, for the project page. Null when the person does not see the project.
     *
     * @return array{decks: list<array<string, mixed>>, can_manage: bool, has_model: bool, ready: bool}|null
     */
    public function listing(User $user, string $projectId): ?array
    {
        $p = $this->projects->find($projectId);
        if ($p === null || ! $this->projects->sees((string) $user->getKey(), $p)) {
            return null;
        }
        $canManage = $this->mayChange($user, $p);
        if (! $this->ready()) {
            return ['decks' => [], 'can_manage' => $canManage, 'has_model' => false, 'ready' => false];
        }
        $rows = DB::table(ContentProjects::ITEMS)->where('project_id', $p->id)->where('kind', self::KIND)->whereNull('deleted_at')
            ->orderBy('created_at')->limit(200)->get(['id', 'name', 'facts', 'created_at']);
        $counts = $rows->isEmpty() ? [] : DB::table(self::SLIDES)->whereIn('deck_id', $rows->pluck('id')->all())
            ->groupBy('deck_id')->selectRaw('deck_id, count(*) as n')->pluck('n', 'deck_id')->all();
        $decks = [];
        foreach ($rows as $r) {
            $facts = json_decode((string) ($r->facts ?? ''), true) ?: [];
            $decks[] = ['id' => (string) $r->id, 'name' => (string) $r->name, 'slides' => (int) ($counts[(string) $r->id] ?? 0),
                'made_by' => (string) ($facts['made_by'] ?? 'template'), 'created_at' => (string) $r->created_at];
        }
        [$ownerKind, $ownerId] = ContentProjects::owner($p);
        $hasModel = $canManage && $this->models->forOwner($ownerKind, $ownerId, (string) $user->getKey()) !== null;

        return ['decks' => $decks, 'can_manage' => $canManage, 'has_model' => $hasModel, 'ready' => true];
    }

    /**
     * One deck with its slides in order. Null when the person does not see it.
     *
     * @return array<string, mixed>|null
     */
    public function view(User $user, string $projectId, string $deckId): ?array
    {
        [$p, $deck] = $this->located($projectId, $deckId);
        if ($p === null || ! $this->projects->sees((string) $user->getKey(), $p)) {
            return null;
        }
        $facts = json_decode((string) ($deck->facts ?? ''), true) ?: [];
        $slides = [];
        foreach ($this->slideRows((string) $deck->id) as $s) {
            $slides[] = [
                'id' => (string) $s->id, 'position' => (int) $s->position, 'layout' => (string) $s->layout,
                'heading' => (string) $s->heading, 'body' => (string) ($s->body ?? ''), 'notes' => (string) ($s->notes ?? ''),
                'picture_path' => $s->picture_path !== null ? (string) $s->picture_path : null,
                'picture_url' => $s->picture_path !== null ? '/workspace/content/'.$p->id.'/decks/'.$deck->id.'/slides/'.$s->id.'/picture' : null,
            ];
        }

        return [
            'id' => (string) $deck->id, 'name' => (string) $deck->name, 'concept' => (string) ($facts['concept'] ?? ''),
            'made_by' => (string) ($facts['made_by'] ?? 'template'),
            'project' => ['id' => (string) $p->id, 'name' => (string) $p->name, 'status' => (string) $p->status],
            'can_manage' => $this->mayChange($user, $p),
            'layouts' => self::LAYOUTS,
            'slides' => $slides,
        ];
    }

    /**
     * The PDF file of one deck: one page for each slide, in the order of the deck. Null when the
     * person does not see the deck. 'bytes' is null when the writer cannot write a letter of the
     * deck. The print view serves that deck.
     *
     * @return array{name: string, bytes: ?string}|null
     */
    public function pdfFile(User $user, string $projectId, string $deckId): ?array
    {
        $view = $this->view($user, $projectId, $deckId);
        if ($view === null) {
            return null;
        }
        $pictures = [];
        foreach ($view['slides'] as $s) {
            $pic = $s['picture_path'] === null ? null : $this->picture($user, $projectId, $deckId, $s['id']);
            if ($pic !== null) {
                $pictures[$s['id']] = $pic['path'];
            }
        }
        $name = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $view['name']), '-');

        return ['name' => ($name === '' ? 'deck' : substr($name, 0, 80)).'.pdf', 'bytes' => $this->pdf->write($view, $pictures)];
    }

    // ── Building ─────────────────────────────────────────────────────────────────────────────

    /**
     * Builds a deck from a concept. With $useModel and a model connection of the owner, the model
     * writes the first draft. Otherwise the template deck is made.
     * Returns ['id' => ..., 'made_by' => model|template] or ['error' => one sentence].
     *
     * @return array{id?: string, made_by?: string, error?: string}
     */
    public function build(User $user, string $projectId, string $concept, ?string $title = null, bool $useModel = true): array
    {
        if (! $this->ready()) {
            return ['error' => __('This box needs a database update before that can be saved.')];
        }
        $p = $this->projects->find($projectId);
        if ($p === null || ! $this->projects->sees((string) $user->getKey(), $p)) {
            return ['error' => __('That project was not found.')];
        }
        if (! $this->mayChange($user, $p)) {
            return ['error' => __(self::MANAGERS_ONLY)];
        }
        if ($p->status !== 'active') {
            return ['error' => __('Bring the project back from the archive first.')];
        }
        $concept = trim(DeckShape::clean($concept));
        $title = $title !== null ? trim(DeckShape::clean($title)) : '';
        if ($concept === '') {
            return ['error' => __('Write the concept first. A few lines are enough.')];
        }
        if (mb_strlen($concept) > self::CONCEPT_MAX) {
            return ['error' => __('The concept is too long. Keep it to a few lines.')];
        }
        $title = mb_substr($title, 0, DeckShape::TITLE_MAX);

        $llm = null;
        if ($useModel) {
            [$ownerKind, $ownerId] = ContentProjects::owner($p);
            $llm = $this->models->forOwner($ownerKind, $ownerId, (string) $user->getKey());
        }
        if ($llm !== null) {
            $raw = $this->drafter->draft($concept, $title !== '' ? $title : null, $llm);
            if ($raw === null) {
                return ['error' => __(self::NO_ANSWER)];
            }
            $draft = DeckShape::read($raw);
            if ($draft === null) {
                return ['error' => __(self::REFUSED)];
            }
            $name = $title !== '' ? $title : $draft['title'];
            $slides = $draft['slides'];
            $madeBy = 'model';
        } else {
            $name = $title !== '' ? $title : self::firstLine($concept);
            $slides = self::template($name, $concept);
            $madeBy = 'template';
        }

        $id = (string) Str::uuid();
        $now = now();
        DB::transaction(function () use ($id, $p, $name, $concept, $madeBy, $slides, $user, $now) {
            DB::table(ContentProjects::ITEMS)->insert([
                'id' => $id, 'project_id' => $p->id, 'kind' => self::KIND, 'name' => mb_substr($name, 0, 200),
                // A deck has no file. The path names the deck and never matches a file.
                'path' => 'deck:'.$id,
                'facts' => json_encode(['concept' => $concept, 'made_by' => $madeBy], JSON_UNESCAPED_UNICODE),
                'added_by' => (string) $user->getKey(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $rows = [];
            foreach (array_values($slides) as $i => $s) {
                $rows[] = [
                    'id' => (string) Str::uuid(), 'deck_id' => $id, 'position' => $i + 1, 'layout' => $s['layout'],
                    'heading' => mb_substr($s['heading'], 0, DeckShape::HEADING_MAX), 'body' => $s['body'], 'picture_path' => null,
                    'notes' => $s['notes'], 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            DB::table(self::SLIDES)->insert($rows);
            DB::table(ContentProjects::TABLE)->where('id', $p->id)->update(['updated_at' => $now]);
        });

        return ['id' => $id, 'made_by' => $madeBy];
    }

    /**
     * The template deck: the six slides of a first draft. The title slide holds the title and the
     * concept as written. The other slides hold only their headings, for the person to fill.
     *
     * @return list<array{role: string, layout: string, heading: string, body: string, notes: string}>
     */
    public static function template(string $title, string $concept): array
    {
        $slides = [];
        foreach (DeckShape::ROLES as $role => $layout) {
            $slides[] = $role === 'title'
                ? ['role' => $role, 'layout' => $layout, 'heading' => $title, 'body' => $concept, 'notes' => '']
                : ['role' => $role, 'layout' => $layout, 'heading' => \App\Support\Words::of(self::TEMPLATE_HEADINGS[$role]), 'body' => '', 'notes' => ''];
        }

        return $slides;
    }

    // ── Changing ─────────────────────────────────────────────────────────────────────────────

    public function rename(User $user, string $projectId, string $deckId, string $name): ?string
    {
        [, $deck, $problem] = $this->managed($user, $projectId, $deckId);
        if ($problem !== null) {
            return $problem;
        }
        $name = trim(DeckShape::clean($name));
        if ($name === '') {
            return __('Give the deck a name first.');
        }
        DB::table(ContentProjects::ITEMS)->where('id', $deck->id)->update(['name' => mb_substr($name, 0, 200), 'updated_at' => now()]);

        return null;
    }

    /**
     * Saves one slide. $d holds layout, heading, body, notes and picture_path (null or '' takes
     * the picture away).
     *
     * @param  array<string, mixed>  $d
     */
    public function saveSlide(User $user, string $projectId, string $deckId, string $slideId, array $d): ?string
    {
        [$p, $deck, $problem] = $this->managed($user, $projectId, $deckId);
        if ($problem !== null) {
            return $problem;
        }
        $slide = $this->slide((string) $deck->id, $slideId);
        if ($slide === null) {
            return __('That slide was not found.');
        }
        $layout = (string) ($d['layout'] ?? $slide->layout);
        if (! in_array($layout, self::LAYOUTS, true)) {
            return __('That layout does not exist.');
        }
        $heading = trim(DeckShape::clean((string) ($d['heading'] ?? '')));
        $body = trim(DeckShape::clean((string) ($d['body'] ?? '')));
        $notes = trim(DeckShape::clean((string) ($d['notes'] ?? '')));
        if (mb_strlen($heading) > DeckShape::HEADING_MAX || mb_strlen($body) > self::TEXT_MAX || mb_strlen($notes) > self::TEXT_MAX) {
            return __('That text is too long for one slide.');
        }
        $picture = null;
        $choice = trim((string) ($d['picture_path'] ?? ''));
        if ($choice !== '') {
            [$picture, $why] = $this->pictureChoice($p, $choice);
            if ($why !== null) {
                return $why;
            }
        }
        DB::table(self::SLIDES)->where('id', $slide->id)->update([
            'layout' => $layout, 'heading' => $heading, 'body' => $body, 'notes' => $notes, 'picture_path' => $picture, 'updated_at' => now(),
        ]);
        $this->touch($deck, (string) $p->id);

        return null;
    }

    /**
     * Adds an empty slide after another slide, or at the end.
     *
     * @return array{id?: string, error?: string}
     */
    public function addSlide(User $user, string $projectId, string $deckId, string $layout, ?string $afterId = null): array
    {
        [$p, $deck, $problem] = $this->managed($user, $projectId, $deckId);
        if ($problem !== null) {
            return ['error' => $problem];
        }
        if (! in_array($layout, self::LAYOUTS, true)) {
            return ['error' => __('That layout does not exist.')];
        }
        $rows = $this->slideRows((string) $deck->id);
        if (count($rows) >= self::MAX_SLIDES) {
            return ['error' => trans_choice('{1} A deck holds at most :max_slides slide.|[2,*] A deck holds at most :max_slides slides.', self::MAX_SLIDES, ['max_slides' => self::MAX_SLIDES])];
        }
        $ids = array_map(fn ($s) => (string) $s->id, $rows);
        $at = count($ids);
        if ($afterId !== null && $afterId !== '') {
            $found = array_search($afterId, $ids, true);
            if ($found === false) {
                return ['error' => __('That slide was not found.')];
            }
            $at = (int) $found + 1;
        }
        $id = (string) Str::uuid();
        array_splice($ids, $at, 0, [$id]);
        $now = now();
        DB::transaction(function () use ($id, $deck, $layout, $ids, $now) {
            DB::table(self::SLIDES)->insert([
                'id' => $id, 'deck_id' => $deck->id, 'position' => 0, 'layout' => $layout, 'heading' => '', 'body' => '',
                'picture_path' => null, 'notes' => '', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->number($ids);
        });
        $this->touch($deck, (string) $p->id);

        return ['id' => $id];
    }

    /** Removes one slide. A deck keeps at least one slide. */
    public function removeSlide(User $user, string $projectId, string $deckId, string $slideId): ?string
    {
        [$p, $deck, $problem] = $this->managed($user, $projectId, $deckId);
        if ($problem !== null) {
            return $problem;
        }
        $ids = array_map(fn ($s) => (string) $s->id, $this->slideRows((string) $deck->id));
        $at = array_search($slideId, $ids, true);
        if ($at === false) {
            return __('That slide was not found.');
        }
        if (count($ids) === 1) {
            return __('A deck keeps at least one slide.');
        }
        array_splice($ids, (int) $at, 1);
        DB::transaction(function () use ($slideId, $ids) {
            DB::table(self::SLIDES)->where('id', $slideId)->delete();
            $this->number($ids);
        });
        $this->touch($deck, (string) $p->id);

        return null;
    }

    /**
     * Lane post-org-join (W-0646 follow-up). Removes a whole deck. The person confirms first: without
     * $confirmed nothing changes and the answer says what would go. The deck item and all its slides go
     * in one act, so no slide is left behind.
     */
    public function remove(User $user, string $projectId, string $deckId, bool $confirmed): ?string
    {
        [$p, $deck, $problem] = $this->managed($user, $projectId, $deckId);
        if ($problem !== null) {
            return $problem;
        }
        if (! $confirmed) {
            return __('Confirm first. Removing the deck also removes its slides, and it cannot be undone.');
        }
        DB::transaction(function () use ($deck) {
            DB::table(self::SLIDES)->where('deck_id', $deck->id)->delete();
            DB::table(ContentProjects::ITEMS)->where('id', $deck->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        });
        DB::table(ContentProjects::TABLE)->where('id', $p->id)->update(['updated_at' => now()]);

        return null;
    }

    /**
     * Puts the slides in a new order. $order holds every slide id of the deck once.
     *
     * @param  list<string>  $order
     */
    public function reorder(User $user, string $projectId, string $deckId, array $order): ?string
    {
        [$p, $deck, $problem] = $this->managed($user, $projectId, $deckId);
        if ($problem !== null) {
            return $problem;
        }
        $ids = array_map(fn ($s) => (string) $s->id, $this->slideRows((string) $deck->id));
        $order = array_values(array_map('strval', $order));
        $sortedNew = $order;
        $sortedOld = $ids;
        sort($sortedNew);
        sort($sortedOld);
        if ($sortedNew !== $sortedOld) {
            return __('The new order must hold every slide of the deck once.');
        }
        DB::transaction(fn () => $this->number($order));
        $this->touch($deck, (string) $p->id);

        return null;
    }

    // ── Pictures ─────────────────────────────────────────────────────────────────────────────

    /**
     * The pictures and folders of one folder of the owner's media folder, to choose a picture for
     * a slide. Null when the person may not change the deck.
     *
     * @return array{entries: list<array<string, mixed>>, dir: string, has_folder: bool}|null
     */
    public function pictureChoices(User $user, string $projectId, string $deckId, string $dir = ''): ?array
    {
        [$p, , $problem] = $this->managed($user, $projectId, $deckId);
        if ($problem !== null) {
            return null;
        }
        [$ownerKind, $ownerId] = ContentProjects::owner($p);
        $root = $this->folder->root($ownerKind, $ownerId);
        if ($root === null) {
            return ['entries' => [], 'dir' => '', 'has_folder' => false];
        }
        $full = $this->folder->resolve($root, $dir);
        if ($full === null || ! is_dir($full)) {
            return ['entries' => [], 'dir' => '', 'has_folder' => true];
        }
        $rel = $full === $root ? '' : (string) $this->folder->relative($root, $full);
        $names = array_slice(@scandir($full) ?: [], 0, self::FOLDER_ENTRIES + 2);
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        $entries = [];
        foreach ($names as $name) {
            if ($name === '' || $name[0] === '.' || is_link($full.DIRECTORY_SEPARATOR.$name)) {
                continue;
            }
            $isDir = is_dir($full.DIRECTORY_SEPARATOR.$name);
            if (! $isDir && self::pictureType($name) === null) {
                continue;
            }
            $entries[] = ['choice' => ltrim($rel.'/'.$name, '/'), 'name' => $name, 'folder' => $isDir];
        }

        return ['entries' => $entries, 'dir' => $rel, 'has_folder' => true];
    }

    /**
     * The real path and the content type of the picture of one slide, when the person sees the
     * deck and the picture is still a picture inside the owner's media folder. Otherwise null.
     *
     * @return array{path: string, type: string}|null
     */
    public function picture(User $user, string $projectId, string $deckId, string $slideId): ?array
    {
        [$p, $deck] = $this->located($projectId, $deckId);
        if ($p === null || ! $this->projects->sees((string) $user->getKey(), $p)) {
            return null;
        }
        $slide = $this->slide((string) $deck->id, $slideId);
        if ($slide === null || $slide->picture_path === null || $slide->picture_path === '') {
            return null;
        }
        [$ownerKind, $ownerId] = ContentProjects::owner($p);
        $root = $this->folder->root($ownerKind, $ownerId);
        $full = $root === null ? null : $this->folder->resolve($root, (string) $slide->picture_path);
        $type = $full === null ? null : self::pictureType($full);
        if ($full === null || $type === null || ! is_file($full)) {
            return null;
        }

        return ['path' => $full, 'type' => $type];
    }

    /** The content type of a picture file name, or null when it is not a picture a slide shows. */
    public static function pictureType(string $name): ?string
    {
        return self::PICTURE_TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /** @return array{0: ?object, 1: ?object} the project and the deck item, or two nulls */
    private function located(string $projectId, string $deckId): array
    {
        if (! $this->ready() || ! Str::isUuid($deckId)) {
            return [null, null];
        }
        $p = $this->projects->find($projectId);
        if ($p === null) {
            return [null, null];
        }
        $deck = DB::table(ContentProjects::ITEMS)->where('id', $deckId)->where('project_id', $p->id)->where('kind', self::KIND)
            ->whereNull('deleted_at')->first();

        return $deck === null ? [null, null] : [$p, $deck];
    }

    /** @return array{0: ?object, 1: ?object, 2: ?string} the project, the deck and null, or nulls and why the person may not change it */
    private function managed(User $user, string $projectId, string $deckId): array
    {
        [$p, $deck] = $this->located($projectId, $deckId);
        if ($p === null || ! $this->projects->sees((string) $user->getKey(), $p)) {
            return [null, null, __(self::NOT_FOUND)];
        }
        if (! $this->mayChange($user, $p)) {
            return [null, null, __(self::MANAGERS_ONLY)];
        }
        if ($p->status !== 'active') {
            return [null, null, __('Bring the project back from the archive first.')];
        }

        return [$p, $deck, null];
    }

    /**
     * Lane post-org-join. May this person change the decks of this project? For an organization's project
     * that is the agent or a member with the publishing task. For a person's project, its owner.
     */
    private function mayChange(User $user, object $p): bool
    {
        if (($p->organization_id ?? null) !== null) {
            return app(OrgPublishing::class)->may($user, (string) $p->organization_id);
        }

        return $this->projects->manages($user, $p);
    }

    /** @return list<object> the slides of a deck in their order */
    private function slideRows(string $deckId): array
    {
        return DB::table(self::SLIDES)->where('deck_id', $deckId)->orderBy('position')->orderBy('created_at')
            ->limit(self::MAX_SLIDES + 1)->get()->all();
    }

    private function slide(string $deckId, string $slideId): ?object
    {
        return Str::isUuid($slideId) ? DB::table(self::SLIDES)->where('id', $slideId)->where('deck_id', $deckId)->first() : null;
    }

    /** @param  list<string>  $ids  the slide ids in their new order. Each gets its place from 1. */
    private function number(array $ids): void
    {
        foreach (array_values($ids) as $i => $id) {
            DB::table(self::SLIDES)->where('id', $id)->update(['position' => $i + 1]);
        }
    }

    /**
     * The path of a chosen picture relative to the owner's media folder, or a sentence.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function pictureChoice(object $p, string $choice): array
    {
        [$ownerKind, $ownerId] = ContentProjects::owner($p);
        $root = $this->folder->root($ownerKind, $ownerId);
        if ($root === null) {
            return [null, $ownerKind === MediaOwnerFolder::PERSON ? __('Connect your media folder first. Pictures come from there.') : __('The files folder of the organization cannot be used on this box.')];
        }
        $full = $this->folder->resolve($root, $choice);
        if ($full === null || ! is_file($full)) {
            return [null, __('That picture is not in the media folder.')];
        }
        if (self::pictureType($full) === null) {
            return [null, __('Choose a picture file: PNG, JPEG, GIF or WebP.')];
        }
        $rel = $this->folder->relative($root, $full);

        return $rel === null ? [null, __('That picture is not in the media folder.')] : [$rel, null];
    }

    private function touch(object $deck, string $projectId): void
    {
        $now = now();
        DB::table(ContentProjects::ITEMS)->where('id', $deck->id)->update(['updated_at' => $now]);
        DB::table(ContentProjects::TABLE)->where('id', $projectId)->update(['updated_at' => $now]);
    }

    private static function firstLine(string $text): string
    {
        $line = trim((string) strtok($text, "\n"));

        return mb_substr($line !== '' ? $line : __('Deck'), 0, DeckShape::TITLE_MAX);
    }
}
