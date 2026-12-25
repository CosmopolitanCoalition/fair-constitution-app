<?php

namespace App\Services\Assistant\Publish;

use App\Models\User;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Flows\FlowClock;
use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Media\Decks\Decks;
use App\Services\Media\Decks\DeckShape;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Translation\CaptionText;
use App\Services\Media\Translation\TranslationModel;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Organizations\OrgAssets;
use App\Services\Publishing\OutsidePosts;
use App\Services\Publishing\PlatformRules;
use App\Services\Publishing\PostAccounts;
use App\Support\ReaderLanguage;
use App\Support\SpokenTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane publish-tools (W-0647). The assistant tools for decks and outside posts.
 *
 *   ptl_deck      build a deck from a note or from a concept, in a named project, in the project
 *                 in front, or in a new project named from the concept
 *   ptl_drafts    write one draft for each connected outside account of the project's owner
 *   ptl_schedule  set the publish time of one draft
 *   ptl_queue     say what is in the person's post queue, one sentence for each post. Reads only.
 *
 * The three tools that make or change something are of the class that asks first. The values are
 * read from the person's words or from the tool call and shown on an approval card. The work is
 * done only after the person approves it, and every value is checked again at that moment.
 *
 * THESE TOOLS MAKE ONLY DRAFTS. No tool here approves a post for sending, and no tool sends. A
 * post goes out only after the person, or an officer of the owning organization, approves that
 * one post on the Outside posts page. Setting a time on an approved post removes its approval
 * (OutsidePosts::update), so the post waits again.
 *
 * Every tool acts as the person. A project is found only among the projects the person sees
 * (ContentProjects::listing, which Audience decides). Decks are made through Decks::build, posts
 * through OutsidePosts::create and OutsidePosts::update, so every rule of those pages holds here.
 *
 * Text from a model is data. It is checked against a strict shape (PostDraftShape, DeckShape),
 * kept as plain text, shown escaped and never read as an instruction.
 */
class PublishTools
{
    public const DECK = 'ptl_deck';

    public const DRAFTS = 'ptl_drafts';

    public const SCHEDULE = 'ptl_schedule';

    public const QUEUE = 'ptl_queue';

    /** The tools this class answers for. */
    public const TOOLS = [self::DECK, self::DRAFTS, self::SCHEDULE, self::QUEUE];

    /** The page where each post is approved. */
    public const PAGE = '/workspace/posts';

    /** The values each tool takes, in the order the approval card shows them. */
    private const VALUES = [
        self::DECK => ['project', 'new_project', 'source', 'note_id', 'concept', 'made_by', 'sending'],
        self::DRAFTS => ['project', 'accounts', 'written_by', 'uses', 'sending'],
        self::SCHEDULE => ['platform', 'post', 'account', 'goes_to', 'owner', 'time', 'time_zone', 'post_id', 'sending'],
        self::QUEUE => [],
    ];

    /** Words that mean the project in front of the person. */
    private const THIS = 'project_this';

    /** The month names the date reader knows. The words of a person become these (publish_when_words). */
    private const MONTHS = 'january|february|march|april|may|june|july|august|september|october|november|december';

    /** The day names the date reader knows. */
    private const DAYS = 'today|tomorrow|monday|tuesday|wednesday|thursday|friday|saturday|sunday|\+\d days';

    /** The states of a post that a schedule may change. */
    private const OPEN = ['draft', 'waiting', 'approved', 'failed'];

    /** The states the queue tool names. */
    private const QUEUED = ['draft', 'waiting', 'approved', 'sending', 'failed'];

    /** The most posts the queue tool names. */
    private const QUEUE_LINES = 12;

    /** The most drafts of one platform looked at for a schedule. */
    private const CANDIDATES = 20;

    /** The most notes read when a note is named. */
    private const NOTES = 200;

    public const NOT_READY = 'Decks and outside posts are not set up on this box yet.';

    public const POSTS_NOT_READY = 'Outside posts are not set up on this box yet.';

    public const NOT_OWNER = 'Only the owner of the project does that. For a project of an organization that is an officer.';

    public const NO_THIS = 'Open the project first, or say its name.';

    public const DECK_STAYS = 'The deck is a draft in the project. Nothing leaves this box.';

    public const DRAFTS_ONLY = 'Only drafts are made. No tool approves or sends a post. You approve each post on the Outside posts page (:page).';

    public const TIME_ONLY = 'Only the time changes. The post stays a draft and waits for its own approval on the Outside posts page (:page). An approved post loses its approval and waits again.';

    private ?bool $hasDescription = null;

    public function __construct(
        private readonly ContentProjects $projects,
        private readonly Decks $decks,
        private readonly OutsidePosts $posts,
        private readonly PostAccounts $accounts,
        private readonly PlatformRules $rules,
        private readonly TranslationModel $models,
        private readonly MediaOwnerFolder $folder,
        private readonly OrgAssets $orgs,
        private readonly PostDraftWriter $writer,
    ) {}

    // ── Before the card ──────────────────────────────────────────────────────────────────────

    /**
     * The values of one tool call that go on to the check and to the approval card. They are read
     * from the values the call gave, then from the person's words (text), then from the page in
     * front. Only the values the tool knows are kept, in a fixed order, each as plain text.
     *
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>|null  $screen  the screen of the request (ScreenContext::current)
     * @return array<string, string>
     */
    public function prepared(string $userId, string $toolId, array $args, ?array $screen = null): array
    {
        try {
            $user = User::query()->find($userId);
            if ($user === null) {
                return [];
            }

            return match ($toolId) {
                self::DECK => $this->deckValues($user, $args, $screen),
                self::DRAFTS => $this->draftValues($user, $args, $screen),
                self::SCHEDULE => $this->scheduleValues($user, $args),
                default => [],
            };
        } catch (\Throwable $e) {
            // A box that lacks a table reads nothing here. The check then says what is missing.
            report($e);

            return [];
        }
    }

    /**
     * What is missing or wrong before the tool can act, as a sentence to say, or null when every
     * value is complete. It is asked before an approval request is filed, and again before the act.
     *
     * @param  array<string, mixed>  $args
     */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
        if ($toolId === self::QUEUE) {
            return null;
        }
        try {
            $user = User::query()->find($userId);
            if ($user === null) {
                return __('That is not available yet.');
            }

            return match ($toolId) {
                self::DECK => $this->deckPlan($user, $args)['problem'],
                self::DRAFTS => $this->draftPlan($user, $args)['problem'],
                self::SCHEDULE => $this->schedulePlan($user, $args)['problem'],
                default => __('That tool is not built yet.'),
            };
        } catch (\Throwable $e) {
            report($e);

            return __(self::NOT_READY);
        }
    }

    // ── The act, after the person approved it ────────────────────────────────────────────────

    /**
     * Runs one tool for the person. AssistantTools calls this with the person of the permit. The
     * tools that make something reach here only after the person approved the card, and every
     * value is checked again now.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args): array
    {
        try {
            $user = User::query()->find($userId);
            if ($user === null) {
                return ['text' => __('That is not available yet.'), 'data' => []];
            }

            return match ($toolId) {
                self::QUEUE => $this->queue($user),
                self::DECK => $this->makeDeck($user, $args),
                self::DRAFTS => $this->makeDrafts($user, $args),
                self::SCHEDULE => $this->setTime($user, $args),
                default => ['text' => __('That tool is not built yet.'), 'data' => []],
            };
        } catch (\Throwable $e) {
            // The approved request is answered with a sentence, so it does not stay open with no result.
            report($e);

            return ['text' => __('That did not work. Open the Outside posts page or the project page and check what was made.'), 'data' => []];
        }
    }

    // ── Build a deck ─────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>|null  $screen
     * @return array<string, string>
     */
    private function deckValues(User $user, array $args, ?array $screen): array
    {
        $text = trim(self::str($args, 'text'));
        $me = (string) $user->getKey();
        // A project named in quotes after "in", "into" or "to" is the project. The rest of the words name the concept.
        $quotedProject = '';
        $words = $text;
        $lex = CommandWords::current();
        if ($text !== '' && preg_match('/'.CommandWords::BEFORE.$lex->rawPart('publish_in_project').'\s*["“„«「]([^"”“»」]{1,160})["”“»」]/iu', $text, $m, PREG_OFFSET_CAPTURE)) {
            $quotedProject = trim($m[1][0]);
            $words = trim(substr($text, 0, $m[0][1]).' '.substr($text, $m[0][1] + strlen($m[0][0])));
        }

        // The source: a note, or the words of a concept.
        $noteTitle = trim(self::str($args, 'note'));
        $noteId = trim(self::str($args, 'note_id'));
        // "This note" is the note in front, else the newest note. It names no title.
        $thisNote = $lex->isEither('publish_this_note', self::plain($noteTitle));
        if ($thisNote) {
            $noteTitle = '';
        }
        $quotedNote = '/'.CommandWords::BEFORE.$lex->rawPart('publish_note').'\s*["“„«「]([^"”“»」]{1,200})["”“»」]/iu';
        $saysNote = $thisNote || $noteTitle !== '' || $noteId !== ''
            || ($words !== '' && $lex->holdsRaw('publish_from_note', $words))
            || ($words !== '' && preg_match($quotedNote, $words) === 1);
        if ($noteTitle === '' && $words !== '' && preg_match($quotedNote, $words, $nm)) {
            $noteTitle = trim($nm[1]);
        }
        $note = null;
        $concept = trim(self::str($args, 'concept'));
        if ($saysNote) {
            $note = $this->findNote($me, $noteId, $noteTitle, $screen);
            $concept = $note !== null ? self::noteText($note) : '';
        } elseif ($concept === '') {
            $concept = (string) self::aboutIn($words);
        }
        $concept = mb_substr(trim(DeckShape::clean($concept)), 0, Decks::CONCEPT_MAX);

        // The project: the value given, "this", the page in front, else a new project named from the source.
        $seen = $this->projects->ready() ? $this->projects->listing($user)['projects'] : [];
        $given = trim((string) preg_replace('/\s+/u', ' ', self::str($args, 'project')));
        $given = $given !== '' ? $given : $quotedProject;
        $front = $this->frontProject($seen, $screen);
        $out = ['project' => $given, 'new_project' => 'no'];
        $row = null;
        if (self::meansThis($given)) {
            $row = $front;
            $out['project'] = $row !== null ? (string) $row['name'] : 'this';
        } elseif ($given !== '') {
            $hits = self::named($seen, $given);
            $row = count($hits) === 1 ? $hits[0] : null;
            $out['project'] = $row !== null ? (string) $row['name'] : $given;
            if (count($hits) > 1) {
                $row = null;
            }
        } elseif ($front !== null) {
            $row = $front;
            $out['project'] = (string) $row['name'];
        } else {
            $out['project'] = self::nameFrom($note !== null && trim((string) ($note->title ?? '')) !== '' ? (string) $note->title : $concept);
            $out['new_project'] = __('yes. No project was named, so a new project with this name is made');
        }
        $out['source'] = $saysNote ? __('note: :title', ['title' => $note !== null ? self::noteLabel($note) : ($noteTitle !== '' ? $noteTitle : __('not found'))]) : __('your words');
        if ($note !== null) {
            $out['note_id'] = (string) $note->id;
        }
        $out['concept'] = $concept;
        $llm = null;
        // Only a project the person manages names its owner's model. The check refuses the others.
        if ($row !== null && ($p = $this->projects->find((string) $row['id'])) !== null && $this->projects->manages($user, $p)) {
            [$ownerKind, $ownerId] = ContentProjects::owner($p);
            $llm = $this->models->forOwner($ownerKind, $ownerId, $me);
        } elseif ($out['new_project'] !== 'no') {
            $llm = $this->models->forUser($me);
        }
        $out['made_by'] = $llm !== null ? __('your own model connection writes the first draft') : __('the template: six slides with their headings and your words; nothing is invented');
        $out['sending'] = __(self::DECK_STAYS);
        if ($row !== null && count(array_filter($seen, fn ($r) => self::plain((string) $r['name']) === self::plain((string) $row['name']))) > 1) {
            $out['project_id'] = (string) $row['id'];
        }

        return $out;
    }

    /**
     * The checked values of a deck: the user, the project (or the name of a new one), the concept
     * and the title, or the sentence that says what is missing. Nothing is changed here.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed> always has "problem"
     */
    private function deckPlan(User $user, array $args): array
    {
        if (! $this->decks->ready()) {
            return ['problem' => __(self::NOT_READY)];
        }
        $me = (string) $user->getKey();
        $title = null;
        $concept = mb_substr(trim(DeckShape::clean(self::str($args, 'concept'))), 0, Decks::CONCEPT_MAX);
        // The two values below are words for the person, so the test does not read them: a note has its id, and only a new project says more than "no".
        $noteWord = strtok(__('note: :title'), ':');
        if (self::str($args, 'note_id') !== '' || str_starts_with(self::str($args, 'source'), 'note') || ($noteWord !== false && str_starts_with(self::str($args, 'source'), $noteWord))) {
            $note = $this->findNote($me, self::str($args, 'note_id'), '', null, false);
            if ($note === null) {
                return ['problem' => __('I do not find that note among your notes.')];
            }
            $concept = mb_substr(trim(DeckShape::clean(self::noteText($note))), 0, Decks::CONCEPT_MAX);
            $title = trim((string) ($note->title ?? '')) !== '' ? (string) $note->title : null;
        }
        if ($concept === '') {
            return ['problem' => __('Say what the deck is about. For example: build a deck about a tool library for our street.')];
        }
        $base = ['problem' => null, 'user' => $user, 'concept' => $concept, 'title' => $title];
        if (! in_array(trim(self::str($args, 'new_project')), ['', 'no'], true)) {
            $name = trim(self::str($args, 'project'));
            if ($name === '') {
                return ['problem' => __('Give the project a name first.')];
            }

            return $base + ['project' => null, 'new_name' => mb_substr($name, 0, 160)];
        }
        [$row, $problem] = $this->exactProject($user, self::str($args, 'project'), self::str($args, 'project_id'));
        if ($problem !== null) {
            return ['problem' => $problem];
        }
        $p = $this->projects->find((string) $row['id']);
        if ($p === null) {
            return ['problem' => __('That project was not found.')];
        }
        if (! $this->projects->manages($user, $p)) {
            return ['problem' => __(self::NOT_OWNER)];
        }
        if ($p->status !== 'active') {
            return ['problem' => __('Bring the project back from the archive first.')];
        }

        return $base + ['project' => $p, 'new_name' => null];
    }

    /**
     * Makes the deck after the yes. A new project is made first when the card said so. When the
     * deck cannot be made, the new project is removed again.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    private function makeDeck(User $user, array $args): array
    {
        $plan = $this->deckPlan($user, $args);
        if ($plan['problem'] !== null) {
            return ['text' => (string) $plan['problem'], 'data' => []];
        }
        $project = $plan['project'];
        $made = false;
        if ($project === null) {
            $new = $this->projects->create($user, (string) $plan['new_name']);
            if (isset($new['error'])) {
                return ['text' => (string) $new['error'], 'data' => []];
            }
            $made = true;
            $project = $this->projects->find((string) $new['id']);
            if ($project === null) {
                return ['text' => __('That project was not found.'), 'data' => []];
            }
            if ($this->hasDescription()) {
                // The concept of the deck is the first description of the new project.
                DB::table(ContentProjects::TABLE)->where('id', $project->id)->update(['description' => (string) $plan['concept']]);
            }
        }
        $built = $this->decks->build($user, (string) $project->id, (string) $plan['concept'], $plan['title'], true);
        if (isset($built['error'])) {
            if ($made) {
                // The project was made only for this deck. It is removed again, so nothing is left half made.
                DB::table(ContentProjects::TABLE)->where('id', $project->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
            }

            return ['text' => (string) $built['error'], 'data' => []];
        }
        $deckId = (string) $built['id'];
        $name = (string) DB::table(ContentProjects::ITEMS)->where('id', $deckId)->value('name');
        $slides = DB::table(Decks::SLIDES)->where('deck_id', $deckId)->count();
        $by = ($built['made_by'] ?? 'template') === 'model' ? __('Your model wrote the first draft.') : __('It is the template deck with your words. Fill in the other slides.');

        $facts = ['name' => $name, 'project' => $project->name, 'slides' => $slides, 'by' => $by];

        return ['text' => $made
            ? trans_choice('{1} The deck ":name" is in the new project :project, with :slides slide. :by Open it on the project page to change it. Nothing left this box.|[2,*] The deck ":name" is in the new project :project, with :slides slides. :by Open it on the project page to change it. Nothing left this box.', $slides, $facts)
            : trans_choice('{1} The deck ":name" is in :project, with :slides slide. :by Open it on the project page to change it. Nothing left this box.|[2,*] The deck ":name" is in :project, with :slides slides. :by Open it on the project page to change it. Nothing left this box.', $slides, $facts),
            'data' => ['deck_id' => $deckId, 'project_id' => (string) $project->id]];
    }

    // ── Draft posts ──────────────────────────────────────────────────────────────────────────

    /** What a presentation is about, from the person's own words, or null when they do not say it. */
    private static function aboutIn(string $words): ?string
    {
        return preg_match('/'.CommandWords::BEFORE.CommandWords::current()->rawPart('publish_deck_about').CommandWords::TYPED_GAP.'(.+)$/isu', $words, $m) ? trim($m[1], " \t\n\r.!?") : null;
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>|null  $screen
     * @return array<string, string>
     */
    private function draftValues(User $user, array $args, ?array $screen): array
    {
        $text = trim(self::str($args, 'text'));
        $seen = $this->projects->ready() ? $this->projects->listing($user)['projects'] : [];
        $front = $this->frontProject($seen, $screen);
        $given = trim((string) preg_replace('/\s+/u', ' ', self::str($args, 'project')));
        if ($given === '' && $text !== '') {
            if (preg_match('/["“„«「]([^"”“»」]{1,160})["”“»」]/u', $text, $q)) {
                $given = trim($q[1]);
            } elseif (preg_match('/'.CommandWords::BEFORE.CommandWords::current()->rawPart('publish_posts_for').CommandWords::TYPED_GAP.'(.+)$/isu', $text, $m)) {
                $given = trim((string) preg_replace('/^'.CommandWords::current()->rawPart('publish_project_lead').CommandWords::TYPED_GAP.'/iu', '', trim($m[1], " \t\n\r.!?")));
            }
        }
        $row = null;
        if (self::meansThis($given)) {
            $row = $front;
            $given = $row !== null ? (string) $row['name'] : 'this';
        } elseif ($given !== '') {
            $hits = self::named($seen, $given);
            $row = count($hits) === 1 ? $hits[0] : null;
        } else {
            $row = $front ?? (count($seen) === 1 ? $seen[0] : null);
        }
        $out = ['project' => $row !== null ? (string) $row['name'] : $given, 'accounts' => '', 'written_by' => '', 'uses' => ''];
        $p = $row !== null ? $this->projects->find((string) $row['id']) : null;
        // A project that is only opened to the person names no account and no model of its owner. The check then refuses it.
        if ($p !== null && $this->posts->ready() && ! $this->posts->mayDraft($user, ContentProjects::owner($p)[0] === MediaOwnerFolder::PERSON ? 'user' : 'organization', ContentProjects::owner($p)[1])) {
            $p = null;
        }
        if ($p !== null) {
            [$ownerKind, $ownerId] = ContentProjects::owner($p);
            $postOwner = $ownerKind === MediaOwnerFolder::PERSON ? 'user' : 'organization';
            if ($this->posts->ready()) {
                $out['accounts'] = ReaderLanguage::list(array_map(fn ($a) => (string) $a['label'], $this->accounts->choices($postOwner, $ownerId)));
            }
            $llm = $this->models->forOwner($ownerKind, $ownerId, (string) $user->getKey());
            $out['written_by'] = $llm !== null ? __('your own model connection, one text for each platform') : __('no model connection, so one plain text from the title and the description');
            $uses = [__('the title')];
            if ($this->description($p) !== '') {
                $uses[] = __('the description');
            }
            if ($llm !== null && $this->transcriptItem($p) !== null) {
                $uses[] = __('the transcript');
            }
            $out['uses'] = ReaderLanguage::list($uses);
            if (count(array_filter($seen, fn ($r) => self::plain((string) $r['name']) === self::plain((string) $p->name))) > 1) {
                $out['project_id'] = (string) $p->id;
            }
        }
        $out['sending'] = __(self::DRAFTS_ONLY, ['page' => self::PAGE]);

        return $out;
    }

    /**
     * The checked values of the drafts: the project, the owner of the posts and the accounts.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed> always has "problem"
     */
    private function draftPlan(User $user, array $args): array
    {
        if (! $this->projects->ready()) {
            return ['problem' => __(self::NOT_READY)];
        }
        if (! $this->posts->ready()) {
            return ['problem' => __(self::POSTS_NOT_READY)];
        }
        [$row, $problem] = $this->exactProject($user, self::str($args, 'project'), self::str($args, 'project_id'));
        if ($problem !== null) {
            return ['problem' => $problem];
        }
        $p = $this->projects->find((string) $row['id']);
        if ($p === null) {
            return ['problem' => __('That project was not found.')];
        }
        [$ownerKind, $ownerId] = ContentProjects::owner($p);
        // The posts belong to the owner of the project: the person, or the organization.
        $postOwner = $ownerKind === MediaOwnerFolder::PERSON ? 'user' : 'organization';
        if (! $this->posts->mayDraft($user, $postOwner, $ownerId)) {
            return ['problem' => __(self::NOT_OWNER)];
        }
        $accounts = $this->accounts->choices($postOwner, $ownerId);
        if ($accounts === []) {
            return ['problem' => $postOwner === 'user'
                ? __('You have no outside account to post to. Connect one under Connections first.')
                : __('The organization has no outside account to post to. An officer adds one first.')];
        }

        return ['problem' => null, 'project' => $p, 'owner_kind' => $ownerKind, 'owner_id' => $ownerId, 'post_owner' => $postOwner, 'accounts' => $accounts];
    }

    /**
     * Writes the drafts after the yes: one for each account, each fitted to its platform. Through
     * the owner's own model connection when there is one, else one plain text from the title and
     * the description. A model answer of any other shape is refused and nothing is saved.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    private function makeDrafts(User $user, array $args): array
    {
        $plan = $this->draftPlan($user, $args);
        if ($plan['problem'] !== null) {
            return ['text' => (string) $plan['problem'], 'data' => []];
        }
        $p = $plan['project'];
        $title = trim(DeckShape::clean((string) $p->name));
        $description = $this->description($p);
        $platforms = array_values(array_unique(array_map(fn ($a) => (string) $a['platform'], $plan['accounts'])));
        $llm = $this->models->forOwner((string) $plan['owner_kind'], (string) $plan['owner_id'], (string) $user->getKey());
        $written = null;
        if ($llm !== null) {
            $ask = [];
            foreach ($platforms as $platform) {
                $r = $this->rules->for($platform) ?? [];
                $ask[] = ['platform' => $platform, 'name' => $this->rules->name($platform),
                    'text_max' => isset($r['text_max']) ? (int) $r['text_max'] : null, 'tags_max' => self::tagsMax($platform)];
            }
            $raw = $this->writer->write(['title' => $title, 'description' => $description, 'transcript' => $this->transcript($p), 'platforms' => $ask], $llm);
            if ($raw === null) {
                return ['text' => __('The model did not answer. Nothing was saved. Try again later.'), 'data' => []];
            }
            $written = PostDraftShape::read($raw, $platforms);
            if ($written === null) {
                return ['text' => __('The model answer did not have the shape of a set of posts, so it was refused. Nothing was saved.'), 'data' => []];
            }
        }
        $plain = $description !== '' ? $title."\n\n".$description : $title;
        $made = [];
        $names = [];
        foreach ($plan['accounts'] as $account) {
            $platform = (string) $account['platform'];
            $rules = $this->rules->for($platform) ?? [];
            $one = $written[$platform] ?? ['text' => $plain, 'tags' => [], 'title' => ''];
            $body = PostDraftShape::fit($one['text'], $one['tags'], isset($rules['text_max']) ? (int) $rules['text_max'] : null, self::tagsMax($platform));
            $fields = [];
            foreach ((array) ($rules['fields'] ?? []) as $field) {
                // Only a title the platform needs is filled. A title that changes something else (a channel) is left to the person.
                if (is_array($field) && ($field['key'] ?? null) === 'title' && ! empty($field['required'])) {
                    $value = $one['title'] !== '' ? $one['title'] : $title;
                    $fields['title'] = PostDraftShape::cut($value, isset($field['max']) ? (int) $field['max'] : 100);
                }
            }
            $res = $this->posts->create($user, [
                'owner' => $plan['post_owner'] === 'user' ? 'me' : (string) $plan['owner_id'],
                'platform' => $platform, 'account_kind' => (string) $account['kind'], 'account_ref' => (string) $account['ref'],
                'body' => $body, 'fields' => $fields,
            ]);
            if (! empty($res['ok'])) {
                $made[] = (string) $res['id'];
                $names[] = (string) $account['label'];
            }
        }
        if ($made === []) {
            return ['text' => __('No draft could be saved. Open the Outside posts page and try there.'), 'data' => []];
        }
        $facts = ['count' => count($made), 'name' => $p->name, 'names' => ReaderLanguage::list($names), 'page' => self::PAGE];

        return ['text' => $plan['post_owner'] === 'user'
            ? trans_choice('{1} I made :count draft for :name: :names. Nothing is sent. Each post waits for your approval on the Outside posts page (:page). Add a time and the files there, then approve each post.|[2,*] I made :count drafts for :name: :names. Nothing is sent. Each post waits for your approval on the Outside posts page (:page). Add a time and the files there, then approve each post.', count($made), $facts)
            : trans_choice('{1} I made :count draft for :name: :names. Nothing is sent. Each post waits for the approval of an officer of the organization on the Outside posts page (:page). Add a time and the files there, then approve each post.|[2,*] I made :count drafts for :name: :names. Nothing is sent. Each post waits for the approval of an officer of the organization on the Outside posts page (:page). Add a time and the files there, then approve each post.', count($made), $facts),
            'data' => ['post_ids' => $made]];
    }

    // ── Schedule one post ────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, string>
     */
    private function scheduleValues(User $user, array $args): array
    {
        $text = trim(self::str($args, 'text'));
        $tz = self::zone($user);
        $platform = $this->platformKey(self::str($args, 'platform'));
        if ($platform === null && $text !== '') {
            $platform = $this->platformIn($text);
        }
        $time = trim(self::str($args, 'time'));
        if ($time === '' && $text !== '' && preg_match('/'.CommandWords::BEFORE.CommandWords::current()->rawPart('publish_post_word').'(?:\s+["“„«「][^"”“»」]*["”“»」])?'.CommandWords::TYPED_SPACE.CommandWords::current()->rawPart('publish_post_at').CommandWords::TYPED_SPACE.'(.+)$/isu', $text, $m)) {
            $time = trim($m[1], " \t\n\r.!?");
        }
        if ($platform !== null && $text !== '' && ($time === '' || self::readTime($time, $tz) === null)) {
            $time = $this->timeAfter($text, $platform, $tz) ?? $time;
        }
        $hint = trim(self::str($args, 'post'));
        if ($hint === '' && $text !== '' && preg_match('/["“„«「]([^"”“»」]{1,200})["”“»」]/u', $text, $q)) {
            $hint = trim($q[1]);
        }
        $out = ['platform' => $platform !== null ? $this->rules->name($platform) : trim(self::str($args, 'platform')), 'post' => $hint];
        $found = $platform !== null ? $this->candidates($user, $platform, $hint, self::str($args, 'post_id')) : [];
        if (count($found) === 1) {
            $row = $found[0];
            $out['post'] = self::snippet((string) ($row->body ?? ''));
            $account = $this->accounts->find((string) $row->owner_type, (string) $row->owner_id, $row->account_kind !== null ? (string) $row->account_kind : null, $row->account_ref !== null ? (string) $row->account_ref : null);
            $out['account'] = $account !== null ? (string) $account['label'] : __('not connected');
            if ($account !== null) {
                $out['goes_to'] = (string) $this->posts->goesTo($row, [$account]);
            }
            $out['owner'] = (string) $row->owner_type === 'user' ? __('you') : $this->orgName((string) $row->owner_id);
            $out['post_id'] = (string) $row->id;
        }
        $at = $time !== '' ? self::readTime($time, $tz) : null;
        // A time that was read is kept as year-month-day hour:minute in the person's time zone, so the check after the yes reads the same time.
        // A time given with its own zone ("...Z") is turned into the person's zone first, so the card and the act agree.
        $out['time'] = $at !== null ? $at->setTimezone($tz)->format('Y-m-d H:i') : $time;
        $out['time_zone'] = $tz;
        $out['sending'] = __(self::TIME_ONLY, ['page' => self::PAGE]);

        // The card shows the values in their fixed order.
        $ordered = [];
        foreach (self::VALUES[self::SCHEDULE] as $key) {
            if (array_key_exists($key, $out)) {
                $ordered[$key] = $out[$key];
            }
        }

        return $ordered;
    }

    /**
     * The checked values of a schedule: the one post and the time.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed> always has "problem"
     */
    private function schedulePlan(User $user, array $args): array
    {
        if (! $this->posts->ready()) {
            return ['problem' => __(self::POSTS_NOT_READY)];
        }
        $platform = $this->platformKey(self::str($args, 'platform'));
        if ($platform === null) {
            return ['problem' => __('Say the platform of the post. For example: schedule the Mastodon post for Friday at 10.')];
        }
        $name = $this->rules->name($platform);
        $id = self::str($args, 'post_id');
        $found = $this->candidates($user, $platform, $id !== '' ? '' : self::str($args, 'post'), $id);
        if ($found === []) {
            return ['problem' => $id !== '' ? __('That post was not found, or it can no longer be changed.') : __('You have no :name draft to schedule. Ask me to draft posts for a project first.', ['name' => $name])];
        }
        if (count($found) > 1) {
            return ['problem' => __('Which :name post? Say a few of its first words in quotes. Your :name drafts: :value.', ['name' => $name, 'value' => ReaderLanguage::list(array_map(fn ($r) => '"'.self::snippet((string) ($r->body ?? ''), 40).'"', array_slice($found, 0, 5)))])];
        }
        $time = trim(self::str($args, 'time'));
        if ($time === '') {
            return ['problem' => __('Say the time to publish. For example: schedule the :name post for tomorrow at 9.', ['name' => $name])];
        }
        $tz = self::zone($user);
        $at = self::readTime($time, $tz);
        if ($at === null) {
            return ['problem' => __('I did not understand that time. Say the day and the hour.')];
        }
        if ($at->lessThanOrEqualTo(CarbonImmutable::now())) {
            return ['problem' => __('That time is in the past. Say a time to come.')];
        }

        return ['problem' => null, 'post' => $found[0], 'platform' => $platform, 'at' => $at, 'tz' => $tz];
    }

    /**
     * Sets the time after the yes. The post stays a draft, or waits again; it is never approved here.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    private function setTime(User $user, array $args): array
    {
        $plan = $this->schedulePlan($user, $args);
        if ($plan['problem'] !== null) {
            return ['text' => (string) $plan['problem'], 'data' => []];
        }
        $row = $plan['post'];
        $res = $this->posts->update($user, (string) $row->id, ['publish_at' => $plan['at']->utc()->format('Y-m-d\TH:i:s\Z')]);
        if (empty($res['ok'])) {
            return ['text' => (string) ($res['message'] ?? __('That did not work.')), 'data' => []];
        }
        $facts = ['name' => $this->rules->name((string) $plan['platform']), 'at' => self::spoken($plan['at'], (string) $plan['tz']), 'page' => self::PAGE];

        return ['text' => (string) $row->owner_type === 'user'
            ? __('The :name post is set for :at. It is not approved. It waits for your approval on the Outside posts page (:page).', $facts)
            : __('The :name post is set for :at. It is not approved. It waits for the approval of an officer of the organization on the Outside posts page (:page).', $facts),
            'data' => ['post_id' => (string) $row->id]];
    }

    // ── The post queue ───────────────────────────────────────────────────────────────────────

    /**
     * One sentence for each post that has not gone yet, of the person and of the organizations the
     * person writes for. Reads only. One bounded query on the owner index.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function queue(User $user): array
    {
        if (! $this->posts->ready()) {
            return ['text' => __(self::POSTS_NOT_READY), 'data' => []];
        }
        $me = (string) $user->getKey();
        $tz = self::zone($user);
        $orgIds = $this->orgs->orgsOf($me);
        $rows = $this->owned($me, $orgIds)->whereIn('state', self::QUEUED)
            ->orderByRaw('publish_at is null')->orderBy('publish_at')->orderBy('created_at')
            ->limit(self::QUEUE_LINES + 1)->get();
        if ($rows->isEmpty()) {
            return ['text' => __('Your post queue is empty. Ask me to draft posts for a project, or write one on the Outside posts page.'), 'data' => ['posts' => []]];
        }
        $more = $rows->count() > self::QUEUE_LINES;
        $rows = $rows->take(self::QUEUE_LINES);
        $orgNames = $this->orgNames($rows->where('owner_type', 'organization')->pluck('owner_id')->map(fn ($v) => (string) $v)->unique()->values()->all());
        $lines = [];
        $data = [];
        $accounts = [];
        foreach ($rows as $r) {
            $mine = (string) $r->owner_type === 'user';
            $at = $r->publish_at !== null ? CarbonImmutable::parse((string) $r->publish_at) : null;
            $when = $at !== null ? self::spoken($at, $tz) : null;
            // The post is named once, and each state is a whole sentence about it.
            $named = ['platform' => $this->rules->name((string) $r->platform), 'text' => self::snippet((string) ($r->body ?? ''))];
            $facts = ['post' => $mine ? __('Your :platform post ":text"', $named)
                : __('The :platform post of :organization ":text"', $named + ['organization' => $orgNames[(string) $r->owner_id] ?? __('an organization')]), 'time' => (string) $when];
            $lines[] = '- '.match ((string) $r->state) {
                'draft' => match (true) {
                    $when === null => __(':post is a draft with no time yet.', $facts),
                    $mine => __(':post is a draft for :time and needs your approval.', $facts),
                    default => __(':post is a draft for :time and needs the approval of an officer.', $facts),
                },
                'waiting' => match (true) {
                    $when !== null && $mine => __(':post waits for your approval, set for :time.', $facts),
                    $when !== null => __(':post waits for the approval of an officer, set for :time.', $facts),
                    $mine => __(':post waits for your approval, with no time yet.', $facts),
                    default => __(':post waits for the approval of an officer, with no time yet.', $facts),
                },
                'approved' => $when !== null ? __(':post is approved and goes out on :time.', $facts) : __(':post is approved and goes out when it has a time.', $facts),
                'sending' => __(':post is being sent now.', $facts),
                'failed' => __(':post did not go: :reason.', $facts + ['reason' => rtrim((string) ($r->failure ?? __('no reason was kept')), '.')]),
                default => __(':post is in the queue.', $facts),
            };
            // Before an approval the person hears where the post goes, in the words of the page.
            $owner = $r->owner_type.':'.$r->owner_id;
            $accounts[$owner] ??= $this->accounts->accounts((string) $r->owner_type, (string) $r->owner_id);
            $goes = $this->posts->goesTo($r, $accounts[$owner]);
            $lines[count($lines) - 1] .= $goes !== null ? ' '.$goes : '';
            $data[] = ['id' => (string) $r->id, 'platform' => (string) $r->platform, 'state' => (string) $r->state, 'publish_at' => $at?->utc()->format('Y-m-d\TH:i:s\Z')];
        }
        $text = implode("\n", $lines);
        if ($more) {
            $text .= "\n".__('And more on the Outside posts page.');
        }

        return ['text' => $text, 'data' => ['posts' => $data]];
    }

    // ── Posts ────────────────────────────────────────────────────────────────────────────────

    /**
     * The posts of the person and of the given organizations, not deleted.
     *
     * @param  list<string>  $orgIds
     */
    private function owned(string $me, array $orgIds): \Illuminate\Database\Query\Builder
    {
        return DB::table(OutsidePosts::TABLE)->whereNull('deleted_at')->where(function ($w) use ($me, $orgIds) {
            $w->where(fn ($a) => $a->where('owner_type', 'user')->where('owner_id', $me));
            if ($orgIds !== []) {
                $w->orWhere(fn ($b) => $b->where('owner_type', 'organization')->whereIn('owner_id', $orgIds));
            }
        });
    }

    /**
     * The open posts of one platform that this person writes, newest first. With an id, only that
     * post. With words, only the posts whose text holds them.
     *
     * @return list<object>
     */
    private function candidates(User $user, string $platform, string $hint, string $id = ''): array
    {
        if (! $this->posts->ready()) {
            return [];
        }
        $me = (string) $user->getKey();
        $q = $this->owned($me, $this->orgs->orgsOf($me))->where('platform', $platform)->whereIn('state', self::OPEN);
        if ($id !== '') {
            if (! Str::isUuid($id)) {
                return [];
            }
            $q->where('id', $id);
        }
        $rows = $q->orderByDesc('created_at')->limit(self::CANDIDATES)->get()->all();
        $hint = self::plain($hint);
        if ($hint !== '') {
            $rows = array_values(array_filter($rows, fn ($r) => str_contains(self::plain((string) ($r->body ?? '')), $hint)));
        }

        return $rows;
    }

    /** The platform key a name or a key stands for, or null. */
    private function platformKey(string $given): ?string
    {
        $want = self::plain($given);
        if ($want === '') {
            return null;
        }
        foreach ($this->rules->platforms() as $p) {
            $name = self::plain($this->rules->name($p));
            if ($want === $p || $want === $name || $want === strtok($name, ' ')) {
                return $p;
            }
        }

        return null;
    }

    /** The platform named in a sentence, as a whole word. The longest name wins. */
    private function platformIn(string $text): ?string
    {
        $plain = self::plain((string) preg_replace('/[^\p{L}\p{M}\p{N}\s]/u', ' ', $text));
        $best = null;
        $size = 0;
        foreach ($this->rules->platforms() as $p) {
            $name = self::plain($this->rules->name($p));
            foreach (array_unique([$p, $name, (string) strtok($name, ' ')]) as $w) {
                if ($w !== '' && \App\Services\Flows\Spoken\SpokenScript::holds($plain, $w) && mb_strlen($w) > $size) {
                    [$best, $size] = [$p, mb_strlen($w)];
                }
            }
        }

        return $best;
    }

    /**
     * The time that stands right after the name of the platform, for a language that puts the name after the
     * post: "programa la publicación de Facebook para mañana a las 9". Null when the words there are no whole time.
     */
    private function timeAfter(string $text, string $platform, string $tz): ?string
    {
        $name = $this->rules->name($platform);
        foreach (array_unique([$name, (string) strtok($name, ' '), $platform]) as $w) {
            if ($w !== '' && preg_match('/'.CommandWords::BEFORE.CommandWords::current()->rawPart('publish_post_word').CommandWords::AFTER.'.*?'.CommandWords::BEFORE.preg_quote($w, '/').CommandWords::AFTER.'[\s,]*(.+)$/isu', $text, $m)) {
                $time = trim($m[1], " \t\n\r.!?");
                if (self::readTime($time, $tz) !== null) {
                    return $time;
                }
            }
        }

        return null;
    }

    /** The most tags of a first draft on one platform. */
    private static function tagsMax(string $platform): int
    {
        $all = (array) config('publish_tools.tags_max', []);

        return max(0, (int) ($all[$platform] ?? config('publish_tools.tags_default', 3)));
    }

    // ── Projects ─────────────────────────────────────────────────────────────────────────────

    /**
     * The one project a full name stands for, among the projects the person sees, or the sentence
     * to say. With no name, the person's one project. $id tells apart projects that share the name.
     *
     * @return array{0: ?array<string, mixed>, 1: ?string}
     */
    private function exactProject(User $user, string $given, string $id = ''): array
    {
        if (! $this->projects->ready()) {
            return [null, __(self::NOT_READY)];
        }
        $seen = $this->projects->listing($user)['projects'];
        $given = trim($given);
        if (self::meansThis($given)) {
            return [null, __(self::NO_THIS)];
        }
        if ($given === '') {
            if (count($seen) === 1) {
                return [$seen[0], null];
            }

            return [null, $seen === [] ? __('You have no content projects yet. Make one on the Content page.') : __('Which project? Your projects: :seen.', ['seen' => self::listed($seen)])];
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
     * The projects a given name fits: a full name first, else the one name that holds the words.
     *
     * @param  list<array<string, mixed>>  $seen
     * @return list<array<string, mixed>>
     */
    private static function named(array $seen, string $given): array
    {
        $want = self::plain($given);
        if ($want === '') {
            return [];
        }
        $hits = array_values(array_filter($seen, fn ($r) => self::plain((string) $r['name']) === $want));
        if ($hits === []) {
            $hits = array_values(array_filter($seen, fn ($r) => str_contains(self::plain((string) $r['name']), $want)));
        }

        return $hits;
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
        $path = is_array($screen) && is_string($screen['path'] ?? null) ? $screen['path'] : '';
        if (! preg_match('#^/workspace/content/([0-9a-fA-F-]{36})(?:[/?\#]|$)#', $path, $m) || ! Str::isUuid($m[1])) {
            return null;
        }
        foreach ($seen as $r) {
            if (strtolower((string) $r['id']) === strtolower($m[1])) {
                return $r;
            }
        }

        return null;
    }

    /** The description of a project, or an empty text when the node has no description column. */
    private function description(object $p): string
    {
        return $this->hasDescription() ? trim(DeckShape::clean((string) ($p->description ?? ''))) : '';
    }

    private function hasDescription(): bool
    {
        return $this->hasDescription ??= Schema::hasColumn(ContentProjects::TABLE, 'description');
    }

    /** The newest transcript item of a project, or null. */
    private function transcriptItem(object $p): ?object
    {
        return DB::table(ContentProjects::ITEMS)->where('project_id', $p->id)->where('kind', 'transcript')->whereNull('deleted_at')
            ->orderByDesc('created_at')->first(['id', 'name', 'path']);
    }

    /**
     * The text of the newest transcript of a project, as one line, cut to the configured length.
     * Only the start of the file is read. An empty text when there is none or it cannot be read.
     */
    private function transcript(object $p): string
    {
        $item = $this->transcriptItem($p);
        if ($item === null) {
            return '';
        }
        [$ownerKind, $ownerId] = ContentProjects::owner($p);
        $root = $this->folder->root($ownerKind, $ownerId);
        $full = $root !== null ? $this->folder->resolve($root, (string) $item->path) : null;
        if ($full === null || ! is_file($full)) {
            return '';
        }
        $raw = @file_get_contents($full, false, null, 0, max(1024, (int) config('publish_tools.transcript_bytes', 262144)));
        if (! is_string($raw) || $raw === '') {
            return '';
        }
        $raw = mb_scrub($raw, 'UTF-8');
        $lines = CaptionText::parse($raw, CaptionText::formatOf((string) $item->path) ?? 'txt')->texts();
        $text = trim((string) preg_replace('/\s+/u', ' ', implode(' ', $lines)));

        return mb_substr(DeckShape::clean($text), 0, max(200, (int) config('publish_tools.transcript_chars', 6000)));
    }

    // ── Notes ────────────────────────────────────────────────────────────────────────────────

    /**
     * One active note of the person: by its id, the note in front, by its title, else the newest
     * note. A note in the person's locked area is not used. With $fallback false only the id counts.
     *
     * @param  array<string, mixed>|null  $screen
     */
    private function findNote(string $me, string $id, string $title, ?array $screen, bool $fallback = true): ?object
    {
        if (! Schema::hasTable('personal_notes')) {
            return null;
        }
        $base = fn () => DB::table('personal_notes')->where('user_id', $me)->whereNull('deleted_at')->where('status', 'active');
        $note = null;
        if ($id !== '' && Str::isUuid($id)) {
            $note = $base()->where('id', $id)->first(['id', 'title', 'body']);
        } elseif ($fallback) {
            $item = is_array($screen) && is_array($screen['item'] ?? null) ? $screen['item'] : null;
            if ($item !== null && ($item['kind'] ?? null) === 'note' && Str::isUuid((string) ($item['id'] ?? ''))) {
                $note = $base()->where('id', (string) $item['id'])->first(['id', 'title', 'body']);
            }
            if ($note === null && trim($title) !== '') {
                $want = self::plain($title);
                foreach ($base()->orderByDesc('updated_at')->limit(self::NOTES)->get(['id', 'title', 'body']) as $n) {
                    if (self::plain((string) ($n->title ?? '')) === $want) {
                        $note = $n;
                        break;
                    }
                }
                if ($note === null) {
                    return null;
                }
            }
            if ($note === null) {
                $note = $base()->orderByDesc('updated_at')->first(['id', 'title', 'body']);
            }
        }
        if ($note === null || \App\Support\LockedArea::isLocked($me, 'note', (string) $note->id)) {
            return null;
        }

        return $note;
    }

    /** The text of a note as a concept: its title, then its body. */
    private static function noteText(object $note): string
    {
        $title = trim((string) ($note->title ?? ''));
        $body = trim((string) ($note->body ?? ''));

        return $title !== '' ? $title."\n".$body : $body;
    }

    /** A short label of a note for the card: its title, else its first words. */
    private static function noteLabel(object $note): string
    {
        $title = trim((string) ($note->title ?? ''));

        return $title !== '' ? mb_substr($title, 0, 120) : self::snippet((string) ($note->body ?? ''));
    }

    // ── Words and times ──────────────────────────────────────────────────────────────────────

    /**
     * A time from a person's words, in the person's time zone: "tomorrow at 9", "Friday 10am",
     * "2027-01-20 09:00". Null when it cannot be read.
     */
    public static function readTime(string $words, string $tz): ?CarbonImmutable
    {
        $w = mb_strtolower(trim((string) preg_replace('/[。！？，،؟۔।]+$/u', '', \App\Services\Flows\Spoken\SpokenScript::letters($words)), " \t\n\r.!?,"));
        if ($w === '' || mb_strlen($w) > 80) {
            return null;
        }
        // "9 p. m.", the way Spanish writes it, is "9 pm".
        $w = (string) preg_replace('/\b([ap])\s?\.\s?m\b\.?/u', '$1m', $w);
        // "Am 5. März": the full stop after the number of a day is no end.
        $w = (string) preg_replace('/(?<=\d)\.(?=\s+\p{L})/u', '', $w);
        // Only American English writes the month before the day: "5/1/2027" is the 5th of January in every other language.
        if (CommandWords::current()->locale !== 'en') {
            $w = (string) preg_replace('/\b(\d{1,2})\/(\d{1,2})\/(\d{4})\b/', '$1-$2-$3', $w);
        }
        // "The first monday of january" is no day the date reader finds: its "first" is not the first day of a month.
        if (preg_match('/(?<![\p{L}\p{N}:])1 (?:mon|tues|wednes|thurs|fri|satur|sun)day/u', self::plainWhen($w))) {
            return null;
        }
        // A date with its hour is read in two parts: the date reader takes the 9 of "20 january 9" for a year.
        if (($at = self::dayAndHour($w, $tz, false)) !== null) {
            return $at;
        }
        $said = $w;
        // The words of the person's language become the day names and the times that the date reader knows. Small words go out.
        $w = self::plainWhen($w);
        if (! preg_match('/\d|'.self::DAYS.'|next/u', $w)) {
            return null;
        }
        // A bare number after a day is an hour: "tomorrow 9" is tomorrow at 9:00.
        $w = (string) preg_replace('/(?<![\p{L}\p{N}])('.self::DAYS.')\s+(\d{1,2})$/u', '$1 $2:00', $w);
        // "tomorrow pm 5" ("mañana por la tarde a las 5") is tomorrow at 5 pm.
        $w = (string) preg_replace('/\b([ap]m) (\d{1,2}(?::\d{2})?)$/u', '$2 $1', $w);
        try {
            return CarbonImmutable::parse($w, $tz)->second(0);
        } catch (\Throwable) {
            // "Tomorrow at half past seven", "mañana a las 7 y media": the hour is read by the clock words.
            return self::dayAndHour($said, $tz, true);
        }
    }

    /** The words of a time in the words of the date reader, with one space between them. */
    private static function plainWhen(string $words): string
    {
        // An article joined to a number by an apostrophe is a word of its own: "l'8 marzo".
        $words = (string) preg_replace("/(?<=\p{L})['’ʼ](?=\d)/u", ' ', $words);
        $words = trim((string) preg_replace('/\s+/u', ' ', CommandWords::current()->canonicalEither('publish_when_words', $words)));

        // The date reader takes "next" before the day. Many languages say it after: "vendredi prochain", "venerdì prossimo".
        return (string) preg_replace('/(?<![\p{L}\p{N}])('.self::DAYS.') next(?![\p{L}\p{N}])/u', 'next $1', $words);
    }

    /**
     * A day and an hour said one after the other, in either order, or null. $named: a day name
     * ("tomorrow", "Friday") is a day too, not only a date. "20 January at 9", "at 9 on January 20"
     * and "9 January at 20" differ only in the small word before the hour, so that word decides. With
     * no such word the day stands first. Words that are a day alone ("January 20 2028") hold no hour.
     */
    private static function dayAndHour(string $said, string $tz, bool $named): ?CarbonImmutable
    {
        if (self::dayWords($said, $named) !== null) {
            return null;
        }
        $found = [];
        $dayFirst = false;
        foreach (array_reverse(array_slice(\App\Services\Flows\Spoken\SpokenScript::cuts((string) preg_replace('/\s+/u', ' ', $said)), 1)) as $parts) {
            foreach ([0, 1] as $first) {
                $day = self::dayWords($parts[$first], $named);
                $dayFirst = $dayFirst || ($first === 0 && $day !== null);
                $hour = $day === null ? null : self::hourWords($parts[1 - $first]);
                if ($hour !== null) {
                    $found[$first + ($hour[1] ? 0 : 2)] ??= $day.' '.$hour[0];
                }
            }
        }
        if ($dayFirst) {
            // "20 January 25" is no hour before "January 25".
            unset($found[3]);
        }
        if ($found === []) {
            return null;
        }
        try {
            return CarbonImmutable::parse($found[min(array_keys($found))], $tz)->second(0);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Words that are a day and nothing else, in the order the date reader takes them, or null. */
    private static function dayWords(string $said, bool $named): ?string
    {
        $w = self::plainWhen($said);
        if (preg_match('/^(?:\d{4}-\d{1,2}-\d{1,2}|\d{1,2}[-\/]\d{1,2}[-\/]\d{4})$/', $w) || ($named && preg_match('/^(?:next )?(?:'.self::DAYS.')$/u', $w))) {
            return $w;
        }
        // "20th". The ending of "9am" is no ending of a day.
        $day = '(\d{1,2})(?:(?![ap]m)\p{L}{2})?';
        if (! preg_match('/^(?:('.self::DAYS.'),? )?(?:'.$day.' ('.self::MONTHS.')|('.self::MONTHS.') '.$day.'),?(?: (\d{4}))?$/u', $w, $m)) {
            return null;
        }

        return trim(implode(' ', array_filter([$m[1], $m[3].($m[4] ?? ''), $m[2].($m[5] ?? ''), $m[6] ?? ''], fn (string $p) => $p !== '')));
    }

    /** @return array{0: string, 1: bool}|null the hour as HH:MM, and true when a small word such as "at" stands before it */
    private static function hourWords(string $said): ?array
    {
        $w = CommandWords::current()->canonicalEither('publish_when_words', $said);
        $hour = preg_match('/^(?:([ap]m) )?(\d{1,2})(?::(\d{2}))? ?([ap]m)?$/u', self::plainWhen($said), $m) === 1
            ? FlowClock::of((int) $m[2], (int) ($m[3] ?? 0), ($m[1] !== '' ? $m[1] : ($m[4] ?? '')))
            : SpokenAnswers::time($said);

        return $hour === null ? null : [$hour, str_starts_with($w, ' ')];
    }

    /** A time for a person to hear, in their time zone. */
    private static function spoken(CarbonImmutable $at, string $tz): string
    {
        $local = $at->setTimezone($tz);

        return __(':date at :time (:zone)', ['date' => SpokenTime::date($local, 'D j M Y'), 'time' => $local->format('H:i'), 'zone' => $tz]);
    }

    /** The person's time zone, or UTC. */
    private static function zone(User $user): string
    {
        $tz = (string) ($user->getAttribute('timezone') ?: 'UTC');
        try {
            new \DateTimeZone($tz);
        } catch (\Throwable) {
            return 'UTC';
        }

        return $tz;
    }

    /** The name of an organization, read by its key. */
    private function orgName(string $id): string
    {
        return $this->orgNames([$id])[$id] ?? __('an organization');
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function orgNames(array $ids): array
    {
        $ids = array_values(array_filter($ids, fn ($v) => Str::isUuid($v)));
        if ($ids === [] || ! Schema::hasTable('organizations')) {
            return [];
        }

        return DB::table('organizations')->whereIn('id', array_slice($ids, 0, 50))->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
    }

    /** A project name from a concept: its first line, cut at a word. */
    private static function nameFrom(string $text): string
    {
        $line = trim((string) strtok(trim($text), "\n"));
        $line = trim($line, " \t.!?,;:");
        if ($line === '') {
            return __('New deck');
        }
        $name = PostDraftShape::cut($line, 60);

        return mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
    }

    /** The first words of a text, on one line. */
    private static function snippet(string $text, int $max = 50): string
    {
        $one = trim((string) preg_replace('/\s+/u', ' ', DeckShape::clean($text)));

        return $one === '' ? __('(no text)') : PostDraftShape::cut($one, $max);
    }

    /** True when the words mean the project in front of the person. */
    private static function meansThis(string $given): bool
    {
        return CommandWords::current()->isEither(self::THIS, self::plain($given));
    }

    /** The first names of a list, for a sentence. */
    private static function listed(array $rows): string
    {
        $names = array_map(fn ($r) => (string) $r['name'], array_slice($rows, 0, 8));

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
