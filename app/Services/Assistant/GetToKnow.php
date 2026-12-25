<?php

namespace App\Services\Assistant;

use App\Services\Notifications\NotificationSettings;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Setup flow S1.5, person step P3 (W-0776): the assistant gets to know a person, with no model.
 *
 * One question per screen, each with Skip. The questions and their counts live here, in one
 * place: five for every person, fewer for a child (design S1.5 and S9.5), and a short version
 * for a house guest (design S9.6). No question asks an age or a birth date.
 *
 * An answer the person keeps is written three ways:
 *   - a memory through Memories::keep (only while memory is on for the person);
 *   - the quiet hours through NotificationSettings (the fields quiet_on, quiet_from, quiet_until);
 *   - one guide note 'Getting to know you' with the name to use and the help topics first.
 * The seven help tiles are one memory and the step state (assistant_first_steps.help_tiles).
 * The start of the day is step state too (assistant_first_steps.day_start).
 * This class is the one reader of that state: the connection cards of stage 7
 * (SetupRecipes::tilesOf) and the morning brief of S7.5 read it through tiles() and dayStart().
 * The step repeats. The ids of the memories a save kept are step state too
 * (assistant_first_steps.interview_memories): the next save with memory on deletes them first,
 * so a changed answer replaces the old memory and the assistant never holds two answers to one
 * question.
 * The step is finished through NodeAssistant::finishFirstStep. None of this needs a model or a
 * node assistant settings row.
 */
class GetToKnow
{
    /** The questions for every person, in order. */
    public const QUESTIONS = ['call', 'household', 'help', 'day_start', 'quiet'];

    /** The questions for a child: fewer, and none about the household or the day plan. */
    public const CHILD_QUESTIONS = ['call', 'help', 'quiet'];

    /**
     * The questions for a house guest: the short version. A house guest does not set up the
     * connection cards or the morning brief, so no help tiles and no day plan.
     */
    public const GUEST_QUESTIONS = ['call', 'quiet'];

    /** The seven help tiles, in the order the page shows them. They order the P7 connection cards. */
    public const TILES = ['calendar_mail', 'home_devices', 'films_music', 'posts_streams', 'phone_texts', 'work_money', 'community'];

    /** The English words of each tile, for the memory text. */
    private const TILE_WORDS = [
        'calendar_mail' => 'calendar and mail',
        'home_devices' => 'home and devices',
        'films_music' => 'films and music',
        'posts_streams' => 'posts and streams',
        'phone_texts' => 'phone and texts',
        'work_money' => 'work and money',
        'community' => 'my community',
    ];

    /** The title of the one guide note this step writes. */
    public const NOTE_TITLE = 'Getting to know you';

    public function __construct(
        private readonly Memories $memories,
        private readonly NodeAssistant $node,
        private readonly NotificationSettings $notifications,
    ) {}

    /** The questions asked of a person with this setup role (App\Support\SetupContext role). */
    public static function questions(?string $role): array
    {
        return match ($role) {
            'child' => self::CHILD_QUESTIONS,
            'house_guest' => self::GUEST_QUESTIONS,
            default => self::QUESTIONS,
        };
    }

    /** The validation rules of the answers. Every answer may be left out. */
    public static function rules(): array
    {
        $clock = ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'];

        return [
            'call' => ['nullable', 'string', 'max:60'],
            'household' => ['nullable', 'string', 'max:200'],
            'help' => ['nullable', 'array', 'max:'.count(self::TILES)],
            'help.*' => ['string', 'in:'.implode(',', self::TILES)],
            'day_start' => $clock,
            'quiet_from' => $clock,
            'quiet_until' => $clock,
        ];
    }

    /** True when memory is on for this person. A box with no memory tables keeps no memory. */
    public function memoryOn(string $userId): bool
    {
        if (! Schema::hasTable('assistant_memories') || ! Schema::hasTable('assistant_memory_settings')) {
            return false;
        }

        return $this->memories->enabled($userId);
    }

    /**
     * Saves the answers a person kept, then finishes the step. Answers to questions that are not
     * asked of this role are left out.
     *
     * @return array{kept: list<string>, tiles: list<string>, quiet: bool}
     */
    public function save(string $userId, array $answers, ?string $role): array
    {
        $asked = self::questions($role);
        $kept = [];
        $note = [];
        $keptIds = [];
        $memoryOn = $this->memoryOn($userId);
        if ($memoryOn) {
            // A save replaces the memories of the save before it.
            foreach ($this->interviewMemories($userId) as $old) {
                $this->memories->delete($userId, $old);
            }
        }
        $remember = function (string $text, string $kind) use ($userId, $memoryOn, &$kept, &$keptIds) {
            if (! $memoryOn) {
                return;
            }
            try {
                $memory = $this->memories->keep($userId, $text, $kind);
                $kept[] = (string) $memory['text'];
                $keptIds[] = (string) $memory['id'];
            } catch (\DomainException) {
                // The store is full. The other answers still count.
            }
        };

        $call = trim((string) ($answers['call'] ?? ''));
        if (in_array('call', $asked, true) && $call !== '') {
            $remember(__('Call me :name.', ['name' => $call]), 'preference');
            $note[] = __('Call me :name.', ['name' => $call]);
        }
        $household = trim((string) ($answers['household'] ?? ''));
        if (in_array('household', $asked, true) && $household !== '') {
            $remember(__('I live with :people.', ['people' => $household]), 'person');
        }
        $tiles = [];
        if (in_array('help', $asked, true)) {
            $tiles = array_values(array_intersect(self::TILES, array_map('strval', (array) ($answers['help'] ?? []))));
            if ($tiles !== []) {
                $words = ReaderLanguage::list(array_map(fn ($t) => __(self::TILE_WORDS[$t]), $tiles));
                $remember(__('I want help with :list.', ['list' => $words]), 'preference');
                $note[] = __('Help me first with :list.', ['list' => $words]);
            }
        }
        $dayStart = (string) ($answers['day_start'] ?? '');
        if (! in_array('day_start', $asked, true)) {
            $dayStart = '';
        }
        if ($dayStart !== '') {
            $remember(__('My day starts at :time.', ['time' => $dayStart]), 'routine');
        }
        $quiet = false;
        $from = (string) ($answers['quiet_from'] ?? '');
        $until = (string) ($answers['quiet_until'] ?? '');
        if (in_array('quiet', $asked, true) && $from !== '' && $until !== '' && $from !== $until) {
            rescue(fn () => $this->notifications->save($userId, ['quiet_on' => true, 'quiet_from' => $from, 'quiet_until' => $until]), null, false);
            $quiet = true;
            $remember(__('Keep quiet from :from to :until.', ['from' => $from, 'until' => $until]), 'routine');
        }

        if ($note !== []) {
            rescue(fn () => $this->writeNote($userId, implode("\n", $note)), null, false);
        }
        $this->keepState($userId, $tiles, $dayStart === '' ? null : $dayStart, $memoryOn ? array_values(array_unique($keptIds)) : null);
        $this->node->finishFirstStep($userId);

        return ['kept' => $kept, 'tiles' => $tiles, 'quiet' => $quiet];
    }

    /** The help tiles of the person, from the step state. Empty when none were kept. */
    public function tiles(string $userId): array
    {
        if (! $this->tilesReady()) {
            return [];
        }
        $raw = DB::table('assistant_first_steps')->where('user_id', $userId)->value('help_tiles');
        $list = is_string($raw) ? json_decode($raw, true) : $raw;

        return array_values(array_intersect(self::TILES, array_map('strval', (array) ($list ?? []))));
    }

    /** The start of the person's day ('HH:MM') from the step state, or null when none was kept. */
    public function dayStart(string $userId): ?string
    {
        if (! $this->dayStartReady()) {
            return null;
        }
        $raw = DB::table('assistant_first_steps')->where('user_id', $userId)->value('day_start');

        return is_string($raw) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $raw) ? $raw : null;
    }

    /** The kept memories of the person, newest first: the answer to 'what do you know about me'. */
    public function known(string $userId, int $limit = 20): array
    {
        if (! Schema::hasTable('assistant_memories')) {
            return [];
        }
        $out = [];
        foreach ($this->memories->all($userId, 'kept') as $m) {
            if (($m['readable'] ?? false) && count($out) < $limit) {
                $out[] = (string) $m['text'];
            }
        }

        return $out;
    }

    private function tilesReady(): bool
    {
        return Schema::hasTable('assistant_first_steps') && Schema::hasColumn('assistant_first_steps', 'help_tiles');
    }

    private function dayStartReady(): bool
    {
        return Schema::hasTable('assistant_first_steps') && Schema::hasColumn('assistant_first_steps', 'day_start');
    }

    private function idsReady(): bool
    {
        return Schema::hasTable('assistant_first_steps') && Schema::hasColumn('assistant_first_steps', 'interview_memories');
    }

    /** The ids of the memories the last save of the step kept. */
    private function interviewMemories(string $userId): array
    {
        if (! $this->idsReady()) {
            return [];
        }
        $raw = DB::table('assistant_first_steps')->where('user_id', $userId)->value('interview_memories');
        $list = is_string($raw) ? json_decode($raw, true) : $raw;

        return array_values(array_filter(array_map('strval', (array) ($list ?? [])), fn ($id) => $id !== ''));
    }

    /**
     * The tiles, the start of the day and the kept memory ids are the step state. The row is
     * written even with no tiles, so the step reads as answered. A save replaces the answers of
     * the save before it. $memoryIds null leaves the ids as they are (memory is off).
     */
    private function keepState(string $userId, array $tiles, ?string $dayStart, ?array $memoryIds): void
    {
        if (! $this->tilesReady()) {
            return;
        }
        $exists = DB::table('assistant_first_steps')->where('user_id', $userId)->exists();
        $values = ['help_tiles' => json_encode(array_values($tiles)), 'updated_at' => now()];
        if ($this->dayStartReady()) {
            $values['day_start'] = $dayStart;
        }
        if ($memoryIds !== null && $this->idsReady()) {
            $values['interview_memories'] = json_encode($memoryIds);
        }
        if ($exists) {
            DB::table('assistant_first_steps')->where('user_id', $userId)->update($values);
        } else {
            DB::table('assistant_first_steps')->insert($values + ['user_id' => $userId, 'created_at' => now()]);
        }
    }

    /** One active guide note of the person with this title, made or replaced. */
    private function writeNote(string $userId, string $body): void
    {
        if (! Schema::hasTable('personal_notes')) {
            return;
        }
        $title = __(self::NOTE_TITLE);
        $row = DB::table('personal_notes')->where('user_id', $userId)->where('section', 'guide')
            ->where('title', $title)->whereNull('deleted_at')->first();
        if ($row !== null) {
            DB::table('personal_notes')->where('id', $row->id)->update(['body' => $body, 'status' => 'active', 'updated_at' => now()]);

            return;
        }
        DB::table('personal_notes')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'section' => 'guide', 'title' => $title, 'body' => $body,
            'pinned' => false, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
