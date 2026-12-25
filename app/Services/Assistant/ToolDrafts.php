<?php

namespace App\Services\Assistant;

use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-0525 - drafted tools of the assistant.
 *
 * A person, or an automation workflow that holds a key of that person, drafts a tool: a name, one
 * sentence and a few phrases that start one routine of the same person. A drafted tool is inactive:
 * its phrases start nothing. It is published only after its owner approves the request to publish
 * it, on their own approval card. The owner can withdraw a published tool, which makes it inactive.
 *
 * A published tool starts the routine through the routine service, as a spoken start. Each step of
 * the routine passes its own permission check and its own approval, so a drafted tool gives no
 * right the owner does not hold. A phrase of a drafted tool is asked after every built-in command
 * and after the owner's own routine phrases, so it never takes the place of one.
 */
class ToolDrafts
{
    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const WITHDRAWN = 'withdrawn';

    /** The kind of the approval card that publishes a drafted tool. */
    public const CARD_KIND = 'tool_draft';

    /** The most drafted tools one person keeps. */
    public const MAX_PER_PERSON = 20;

    /** The most phrases one drafted tool has. */
    public const MAX_PHRASES = 5;

    /** How long the request to publish stays open, in minutes. */
    public const CARD_MINUTES = 1440;

    public function __construct(private readonly Approvals $approvals) {}

    /** True when this node has the table. Asked each time, so a node that gets the table later needs no restart. */
    public function ready(): bool
    {
        return Schema::hasTable('assistant_tool_drafts');
    }

    /**
     * The drafted tools of one person, newest first. `state` is what the page shows: inactive
     * (drafted, no request open), waiting (the request to publish is open), active (published)
     * or withdrawn.
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $userId): array
    {
        if (! $this->ready()) {
            return [];
        }
        $this->settle($userId);

        return DB::table('assistant_tool_drafts as d')->leftJoin('routines as r', 'r.id', '=', 'd.routine_id')->where('d.user_id', $userId)
            ->orderByDesc('d.created_at')->orderBy('d.id')->limit(self::MAX_PER_PERSON)
            ->get(['d.id', 'd.name', 'd.does', 'd.phrases', 'd.status', 'd.drafted_by', 'd.approval_id', 'd.published_at', 'd.routine_id', 'r.name as routine_name', 'r.deleted_at as routine_gone'])
            ->map(fn ($d) => [
                'id' => (string) $d->id, 'name' => (string) $d->name, 'does' => (string) $d->does, 'phrases' => self::phrasesOf($d->phrases),
                'routine_id' => (string) $d->routine_id, 'routine' => $d->routine_name !== null && $d->routine_gone === null ? (string) $d->routine_name : null,
                'drafted_by' => (string) $d->drafted_by, 'status' => (string) $d->status,
                'state' => match (true) {
                    $d->status === self::PUBLISHED => 'active',
                    $d->status === self::WITHDRAWN => 'withdrawn',
                    $d->approval_id !== null => 'waiting',
                    default => 'inactive',
                },
                'active' => $d->status === self::PUBLISHED,
                'approval_id' => $d->status === self::DRAFT && $d->approval_id !== null ? (string) $d->approval_id : null,
            ])->all();
    }

    /**
     * Drafts a tool. It is inactive. Returns the id, or a sentence when it cannot be drafted.
     *
     * @param  array{name?: mixed, does?: mixed, phrases?: mixed, routine_id?: mixed}  $d
     * @param  string  $by  person or automation
     * @return array{id: string}|string
     */
    public function draft(string $userId, array $d, string $by = 'person'): array|string
    {
        if (! $this->ready()) {
            return __('This box needs a database update before a tool can be drafted.');
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', is_string($d['name'] ?? null) ? $d['name'] : ''));
        $does = trim((string) preg_replace('/\s+/u', ' ', is_string($d['does'] ?? null) ? $d['does'] : ''));
        if ($name === '' || mb_strlen($name) > 60) {
            return __('Give the tool a name of at most 60 letters.');
        }
        if ($does === '' || mb_strlen($does) > 200) {
            return __('Say in one sentence of at most 200 letters what the tool does.');
        }
        $phrases = [];
        foreach (is_array($d['phrases'] ?? null) ? $d['phrases'] : [] as $phrase) {
            $words = is_string($phrase) ? SpokenTasks::words($phrase) : '';
            if ($words !== '') {
                $phrases[$words] = true;
            }
        }
        $phrases = array_keys($phrases);
        if ($phrases === [] || count($phrases) > self::MAX_PHRASES) {
            return trans_choice('{1} Give one to :max_phrases phrase that starts the tool.|[2,*] Give one to :max_phrases phrases that start the tool.', self::MAX_PHRASES, ['max_phrases' => self::MAX_PHRASES]);
        }
        foreach ($phrases as $words) {
            if (mb_strlen($words) < 4 || mb_strlen($words) > 80 || ! str_contains($words, ' ')) {
                return __('A phrase has two words or more, and at most 80 letters.');
            }
        }
        $routineId = is_string($d['routine_id'] ?? null) ? $d['routine_id'] : '';
        // The tool starts a routine of the same person only. A routine of a household or an organization is not taken.
        $routine = Str::isUuid($routineId) ? DB::table('routines')->where('id', $routineId)->where('user_id', $userId)->whereNull('deleted_at')->first() : null;
        if ($routine === null || (isset($routine->owner_kind) && $routine->owner_kind !== 'person')) {
            return __('Name one of your own routines. The tool starts that routine.');
        }
        $mine = DB::table('assistant_tool_drafts')->where('user_id', $userId)->where('status', '!=', self::WITHDRAWN)->limit(self::MAX_PER_PERSON + 1)->get(['phrases']);
        if ($mine->count() >= self::MAX_PER_PERSON) {
            return trans_choice('{1} You keep at most :max_per_person drafted tool. Remove one first.|[2,*] You keep at most :max_per_person drafted tools. Remove one first.', self::MAX_PER_PERSON, ['max_per_person' => self::MAX_PER_PERSON]);
        }
        foreach ($mine as $other) {
            if (array_intersect($phrases, self::phrasesOf($other->phrases)) !== []) {
                return __('Another of your drafted tools already starts with one of these phrases.');
            }
        }
        $id = (string) Str::uuid();
        DB::table('assistant_tool_drafts')->insert(['id' => $id, 'user_id' => $userId, 'routine_id' => (string) $routine->id, 'name' => $name, 'does' => $does,
            'phrases' => json_encode($phrases), 'status' => self::DRAFT, 'drafted_by' => $by === 'automation' ? 'automation' : 'person',
            'created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id];
    }

    /**
     * Files the request to publish one drafted tool of the person. The tool stays inactive until
     * the owner approves that card. Returns the id of the card, or null when the person has no
     * such draft. A draft whose card still waits keeps that card.
     */
    public function askPublish(string $userId, string $draftId, ?string $keyId = null): ?string
    {
        if (! $this->ready() || ! Str::isUuid($draftId)) {
            return null;
        }
        $this->settle($userId);
        $d = DB::table('assistant_tool_drafts')->where('id', $draftId)->where('user_id', $userId)->whereIn('status', [self::DRAFT, self::WITHDRAWN])->first();
        if ($d === null) {
            return null;
        }
        if ($d->status === self::DRAFT && $d->approval_id !== null) {
            return (string) $d->approval_id;
        }
        $routine = DB::table('routines')->where('id', $d->routine_id)->where('user_id', $userId)->whereNull('deleted_at')->value('name');
        if ($routine === null) {
            return null;
        }
        $lines = [__('New assistant tool: :name', ['name' => $d->name]), (string) $d->does, __('It starts your routine: :routine', ['routine' => $routine]), __('Phrases: :list', ['list' => ReaderLanguage::list(self::phrasesOf($d->phrases))]),
            $d->drafted_by === 'automation' ? __('Drafted by an automation that holds one of your keys.') : __('Drafted by you.'),
            __('The tool is inactive until you approve this request.')];
        $card = $this->approvals->create($userId, ['kind' => self::CARD_KIND, 'title' => mb_substr(__('Publish the tool: :name', ['name' => $d->name]), 0, 200),
            'detail' => implode("\n", $lines), 'risk' => 'normal', 'minutes' => self::CARD_MINUTES], $keyId);
        DB::table('assistant_tool_drafts')->where('id', $d->id)->update(['status' => self::DRAFT, 'approval_id' => (string) $card->id, 'updated_at' => now()]);

        return (string) $card->id;
    }

    /**
     * Reads the answers of the owner. A draft whose card was approved becomes published. A draft
     * whose card was refused or ran out stays inactive, with no card. Only the owner's own cards
     * count: the card is read by its id and by the owner's id.
     */
    public function settle(string $userId): void
    {
        if (! $this->ready()) {
            return;
        }
        $waiting = DB::table('assistant_tool_drafts')->where('user_id', $userId)->where('status', self::DRAFT)->whereNotNull('approval_id')
            ->limit(self::MAX_PER_PERSON)->get(['id', 'approval_id']);
        foreach ($waiting as $d) {
            $card = DB::table('assistant_approvals')->where('id', $d->approval_id)->where('user_id', $userId)->where('kind', self::CARD_KIND)->first(['status', 'expires_at']);
            if ($card !== null && $card->status === 'approved') {
                DB::table('assistant_tool_drafts')->where('id', $d->id)->where('status', self::DRAFT)
                    ->update(['status' => self::PUBLISHED, 'approval_id' => null, 'published_at' => now(), 'updated_at' => now()]);
            } elseif ($card === null || $card->status !== 'pending' || now()->greaterThanOrEqualTo($card->expires_at)) {
                DB::table('assistant_tool_drafts')->where('id', $d->id)->where('status', self::DRAFT)->update(['approval_id' => null, 'updated_at' => now()]);
            }
        }
    }

    /** The owner makes a published tool inactive, or removes a draft. False when the person has no such tool. */
    public function withdraw(string $userId, string $draftId): bool
    {
        if (! $this->ready() || ! Str::isUuid($draftId)) {
            return false;
        }
        $d = DB::table('assistant_tool_drafts')->where('id', $draftId)->where('user_id', $userId)->first(['id', 'status', 'approval_id']);
        if ($d === null) {
            return false;
        }
        if ($d->status === self::PUBLISHED) {
            return DB::table('assistant_tool_drafts')->where('id', $d->id)->update(['status' => self::WITHDRAWN, 'updated_at' => now()]) === 1;
        }
        // A request that still waits is closed with the draft, so a late yes publishes nothing.
        if ($d->approval_id !== null) {
            $this->approvals->decide($userId, (string) $d->approval_id, false, 'screen');
        }

        return DB::table('assistant_tool_drafts')->where('id', $d->id)->delete() === 1;
    }

    /**
     * The routine a published tool of this person starts with exactly these words, or null.
     * $words is lower case with no punctuation. A drafted, waiting or withdrawn tool matches nothing.
     */
    public function match(string $userId, string $words): ?string
    {
        if ($words === '' || ! $this->ready()) {
            return null;
        }
        $this->settle($userId);
        foreach (DB::table('assistant_tool_drafts')->where('user_id', $userId)->where('status', self::PUBLISHED)->limit(self::MAX_PER_PERSON)->get(['routine_id', 'phrases']) as $d) {
            if (in_array($words, self::phrasesOf($d->phrases), true)) {
                return (string) $d->routine_id;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function phrasesOf(mixed $json): array
    {
        $list = json_decode((string) $json, true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
