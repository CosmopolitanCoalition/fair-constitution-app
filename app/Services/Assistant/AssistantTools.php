<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-0523 - the tools the assistant can run today. Each reads or writes the person's own rows,
 * and reads shared rows only from the households its permit names.
 * A handler runs only with a Permit, and only the permission check (AssistantAccess) makes one.
 * So no handler reads a store before the check. tests/Feature/AssistantPermissionsTest.php pins this.
 * The briefing is composed by AssistantService from the other tools, each checked on its own.
 * The tool catalog (ToolCatalog) lists more tools. A tool with no handler here is "not built".
 */
class AssistantTools
{
    private const HANDLERS = ['agenda', 'inbox_summary', 'tasks', 'contacts', 'journal', 'server_status', 'briefing', 'schedule', 'my_organizations', 'play', 'pause', 'next', 'volume', 'show_page',
        // Lane role-rail.
        'rrl_my_seats',
        // form-tools lane (W-0596)
        'frm_forms_here', 'frm_file_form',
        // Lane this-context (W-0598).
        'this_item', 'this_keep',
        // community-read lane (W-0599)
        'community_elections', 'community_representatives', 'community_bills', 'community_meeting', 'community_cases', 'community_balance',
        // Lane personal-acts (W-0600).
        'pac_invite', 'pac_message', 'pac_post', 'pac_setting', 'pac_device',
        // Lane routines-tools (W-0601).
        'rtn_new_laws',
        // Lane ballot-path (W-0602).
        'blt_cast_ballot', 'blt_ballot_approve',
    ];

    /**
     * What is missing before a tool can run, as a sentence to say, or null when the arguments are complete.
     * Asked before an approval request is filed, so the person never approves an empty action.
     *
     * @param  array<string, mixed>  $args
     */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
        // form-tools lane (W-0596): a form filing asks for each missing required field before the approval card.
        if ($toolId === 'frm_file_form') {
            return app(\App\Services\Assistant\Forms\FormTools::class)->missing($args);
        }
        // Lane personal-acts (W-0600): PersonalActs checks the values of its own tools.
        if (in_array($toolId, PersonalActs::TOOLS, true)) {
            return app(PersonalActs::class)->missing($userId, $toolId, $args);
        }
        if ($toolId !== 'schedule') {
            return null;
        }
        if (trim((string) ($args['title'] ?? '')) === '' || trim((string) ($args['starts_at'] ?? '')) === '') {
            return 'Tell me what to book and when. For example: book lunch with Sam on Friday at noon.';
        }
        try {
            $this->when($userId, (string) $args['starts_at']);
        } catch (\Throwable) {
            return 'I did not understand that time. Say the day and the hour.';
        }

        return null;
    }

    private function when(string $userId, string $at): \Carbon\CarbonImmutable
    {
        $tz = (string) (DB::table('users')->where('id', $userId)->value('timezone') ?: 'UTC');

        return \Carbon\CarbonImmutable::parse($at, $tz);
    }

    /** Books one event on the person's own calendar. Runs only after the person approves it. */
    private function schedule(string $userId, array $args): array
    {
        $start = $this->when($userId, (string) ($args['starts_at'] ?? ''));
        $end = $start->addMinutes(max(5, min(1440, (int) ($args['minutes'] ?? 60))));
        $cal = DB::table('personal_calendars')->where('user_id', $userId)->whereNull('household_id')->where('source', 'native')->value('id');
        if (! $cal) {
            $cal = (string) Str::uuid();
            DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $userId, 'name' => 'Calendar', 'source' => 'native', 'created_at' => now(), 'updated_at' => now()]);
        }
        $title = mb_substr(trim((string) $args['title']), 0, 200);
        DB::table('personal_events')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'calendar_id' => $cal, 'title' => $title,
            'starts_at' => $start->utc()->format('Y-m-d H:i:s'), 'ends_at' => $end->utc()->format('Y-m-d H:i:s'),
            'location' => trim((string) ($args['location'] ?? '')) !== '' ? mb_substr(trim((string) $args['location']), 0, 200) : null,
            'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['text' => 'Booked: '.$title.' on '.$start->format('D j M').' at '.$start->format('H:i').'.', 'data' => []];
    }

    /**
     * A read for a guest on a shared display: only what the household shares. No member's own rows.
     * The permit names the one household the guest reads from.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function shared(Permit $permit): array
    {
        $toolId = $permit->toolId;
        if (! $permit->guest || $permit->households === []) {
            return ['text' => AssistantAccess::sentence('guest-not-shared'), 'data' => []];
        }
        $all = app(\App\Services\Household\SharedDisplay::class)->shared((string) $permit->households[0]);
        $rows = collect(match ($toolId) {
            'agenda' => $all['events'], 'tasks' => $all['tasks'], 'journal' => $all['notes'], default => [],
        });
        if ($rows->isEmpty()) {
            return ['text' => ['agenda' => 'Nothing is coming up on the shared calendar.', 'tasks' => 'The shared lists have no open tasks.', 'journal' => 'The household shares no notes.'][$toolId] ?? 'That is not shared with guests.', 'data' => []];
        }

        return ['text' => match ($toolId) {
            'agenda' => "The shared calendar:\n".$rows->map(fn ($e) => '- '.date('D j M H:i', strtotime((string) $e->starts_at)).'  '.$e->title.($e->location ? " ({$e->location})" : ''))->implode("\n"),
            'tasks' => "Open shared tasks:\n".$rows->map(fn ($t) => '- '.$t->title.($t->due_at ? ' (due '.date('j M', strtotime((string) $t->due_at)).')' : ''))->implode("\n"),
            default => "Shared notes:\n".$rows->map(fn ($n) => '- '.Str::limit(($n->title ? $n->title.': ' : '').$n->body, 120))->implode("\n"),
        }, 'data' => []];
    }

    public static function has(string $toolId): bool
    {
        return in_array($toolId, self::HANDLERS, true);
    }

    /** @return list<string> the ids of the tools that have a handler */
    public static function handlers(): array
    {
        return self::HANDLERS;
    }

    /**
     * Runs one tool for the person the permit names. This is the only way into a handler.
     * A guest permit never runs here: a guest reads through shared().
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(Permit $permit, array $args = []): array
    {
        if ($permit->guest || $permit->userId === null) {
            return ['text' => AssistantAccess::sentence('guest-not-shared'), 'data' => []];
        }
        $userId = $permit->userId;

        return match ($permit->toolId) {
            'agenda' => $this->agenda($userId, (int) ($args['days'] ?? 7), $permit->households),
            'inbox_summary' => $this->inbox($userId),
            'tasks' => $this->tasks($userId, (string) ($args['action'] ?? 'list'), (string) ($args['title'] ?? ''), $permit->households),
            'contacts' => $this->contacts($userId, (string) ($args['query'] ?? '')),
            'journal' => $this->journal($userId, (string) ($args['action'] ?? 'add'), (string) ($args['section'] ?? 'note'), (string) ($args['body'] ?? ''), $permit->households),
            'server_status' => ['text' => app(HostHealth::class)->sentence(), 'data' => app(HostHealth::class)->snapshot()],
            'schedule' => $this->schedule($userId, $args),
            'my_organizations' => $this->organizations($userId),
            // W-0554: the media tools. They reach a speaker through the speaker output interface, or this screen.
            'play', 'pause', 'next', 'volume' => app(\App\Services\Media\SoundTools::class)->run($userId, $permit->toolId, $args),
            // W-0591: open a page on the asking screen or on a named paired screen.
            'show_page' => app(\App\Services\Devices\ScreenActs::class)->show($userId, $args),
            // Lane role-rail: the seats the person holds now. The permission check has confirmed a current seat.
            'rrl_my_seats' => app(RoleRailTools::class)->seats($userId),
            // form-tools lane (W-0596): the forms the person may file, and one filing. The filing arm is reached only from an approved request.
            'frm_forms_here' => app(\App\Services\Assistant\Forms\FormTools::class)->mayFile($userId, $args),
            'frm_file_form' => app(\App\Services\Assistant\Forms\FormTools::class)->file($userId, $args),
            // Lane this-context (W-0598): tell about the item in front, or save it to the person's notes after approval.
            'this_item' => app(ThisItem::class)->tool($userId, $args),
            'this_keep' => app(ThisItem::class)->keep($userId, $args),
            // community-read lane (W-0599): six reads of community state, each as the person the permit names.
            'community_elections', 'community_representatives', 'community_bills', 'community_meeting', 'community_cases', 'community_balance' => app(\App\Services\Assistant\Community\CommunityReadTools::class)->answer($userId, $permit->toolId, $args),
            // Lane personal-acts (W-0600): household invite, message, post, setting and home device. Each ran through an approval first.
            'pac_invite', 'pac_message', 'pac_post', 'pac_setting', 'pac_device' => app(PersonalActs::class)->run($userId, $permit->toolId, $args),
            // Lane routines-tools (W-0601): the newest laws in the places where the person is a resident.
            'rtn_new_laws' => app(\App\Services\Routines\CommunityReads::class)->newLaws($userId),
            // Lane ballot-path (W-0602): the ballot tools make a sealed ballot card. They cast nothing themselves.
            'blt_cast_ballot', 'blt_ballot_approve' => app(BallotTools::class)->run($userId, $permit->toolId, $args),
            default => ['text' => 'That tool is not built yet.', 'data' => []],
        };
    }

    /**
     * The ids of the items of one kind that the households of the permit let the person see.
     * The audience class (W-0504) decides, the same as for every other read path.
     *
     * @param  list<string>  $households
     * @return list<string>
     */
    private function sharedRows(string $userId, string $kind, array $households): array
    {
        return $households === [] ? [] : app(\App\Services\Sharing\Audience::class)->readable($userId, $kind, $households);
    }

    /**
     * The organizations the person is an active member of now. The permission check has already
     * confirmed that the person holds an organization role at this moment.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    private function organizations(string $userId): array
    {
        $names = DB::table('org_memberships as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
            ->where('m.user_id', $userId)->where('m.status', 'active')->whereNull('m.deleted_at')
            ->where('o.status', '!=', 'dissolved')->whereNull('o.deleted_at')
            ->orderBy('o.name')->limit(20)->pluck('o.name')->map(fn ($n) => (string) $n)->all();
        if ($names === []) {
            return ['text' => 'You are not an active member of an organization.', 'data' => ['organizations' => []]];
        }

        return ['text' => "You are a member of:\n".implode("\n", array_map(fn ($n) => '- '.$n, $names)), 'data' => ['organizations' => $names]];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function agenda(string $userId, int $days, array $households): array
    {
        $days = max(1, min(31, $days));
        $rows = DB::table('personal_events')->where(fn ($w) => $w->where('user_id', $userId)->orWhereIn('calendar_id', $this->sharedRows($userId, 'calendar', $households))->orWhereIn('id', $this->sharedRows($userId, 'event', $households)))->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')
            ->where('starts_at', '>=', now()->startOfDay())->where('starts_at', '<', now()->startOfDay()->addDays($days))
            ->orderBy('starts_at')->limit(25)->get(['title', 'starts_at', 'location']);
        if ($rows->isEmpty()) {
            return ['text' => $days === 1 ? 'Nothing is on your calendar today.' : "Nothing is on your calendar for the next {$days} days.", 'data' => ['events' => []]];
        }
        $lines = $rows->map(fn ($e) => '- '.date('D j M H:i', strtotime((string) $e->starts_at)).'  '.$e->title.($e->location ? " ({$e->location})" : ''));

        return ['text' => "Your calendar:\n".$lines->implode("\n"), 'data' => ['events' => $rows->all()]];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function inbox(string $userId): array
    {
        $q = DB::table('mail_messages')->where('user_id', $userId)->whereNull('deleted_at');
        $unread = (clone $q)->where('is_read', false)->count();
        $flagged = (clone $q)->where('is_flagged', true)->count();
        $latest = (clone $q)->where('is_read', false)->orderByDesc('received_at')->limit(3)->get(['from_name', 'subject']);
        $text = "You have {$unread} unread and {$flagged} flagged messages.";
        if ($latest->isNotEmpty()) {
            $text .= "\nNewest unread:\n".$latest->map(fn ($m) => '- '.($m->from_name ?: 'Unknown').': '.($m->subject ?: '(no subject)'))->implode("\n");
        }

        return ['text' => $text, 'data' => ['unread' => $unread, 'flagged' => $flagged]];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function tasks(string $userId, string $action, string $title, array $households): array
    {
        if ($action === 'add') {
            $title = trim($title);
            if ($title === '') {
                return ['text' => 'Tell me what the task is. For example: add a task buy milk.', 'data' => []];
            }
            $id = (string) Str::uuid();
            DB::table('personal_tasks')->insert([
                'id' => $id, 'user_id' => $userId, 'title' => Str::limit($title, 240, ''), 'status' => 'open',
                'priority' => 3, 'created_at' => now(), 'updated_at' => now(),
            ]);
            app(\App\Services\Personal\ChangeFeed::class)->record($userId, 'task', $id, 'added');

            return ['text' => 'Added the task: '.Str::limit($title, 240, '').'.', 'data' => ['task_id' => $id]];
        }
        $rows = DB::table('personal_tasks')->where(fn ($w) => $w->where('user_id', $userId)->orWhereIn('project_id', $this->sharedRows($userId, 'task_list', $households)))->whereNull('deleted_at')->where('status', 'open')
            ->orderByRaw('due_at is null')->orderBy('due_at')->orderBy('priority')->limit(15)->get(['title', 'due_at']);
        if ($rows->isEmpty()) {
            return ['text' => 'You have no open tasks.', 'data' => ['tasks' => []]];
        }

        return ['text' => "Your open tasks:\n".$rows->map(fn ($t) => '- '.$t->title.($t->due_at ? ' (due '.date('j M', strtotime((string) $t->due_at)).')' : ''))->implode("\n"), 'data' => ['tasks' => $rows->all()]];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function journal(string $userId, string $action, string $section, string $body, array $households): array
    {
        $section = in_array($section, ['note', 'backlog', 'idea', 'scratch', 'decision'], true) ? $section : 'note';
        if ($action === 'add') {
            $body = trim($body);
            if ($body === '') {
                return ['text' => 'Tell me what the note should say. For example: take a note call the dentist.', 'data' => []];
            }
            $id = (string) Str::uuid();
            DB::table('personal_notes')->insert(['id' => $id, 'user_id' => $userId, 'section' => $section, 'body' => Str::limit($body, 20000, ''), 'created_at' => now(), 'updated_at' => now()]);
            app(\App\Services\Personal\ChangeFeed::class)->record($userId, 'note', $id, 'added');

            return ['text' => 'Saved to '.['note' => 'your notes', 'backlog' => 'the backlog', 'idea' => 'your ideas', 'scratch' => 'the scratch pad', 'decision' => 'your decisions'][$section].'.', 'data' => ['note_id' => $id]];
        }
        $rows = DB::table('personal_notes')->where(fn ($w) => $w->where('user_id', $userId)->orWhereIn('household_id', $households)->orWhereIn('id', $this->sharedRows($userId, 'note', $households)))->whereNull('deleted_at')->where('status', 'active')
            // Lane locked-area (W-0607): the assistant never reads a locked note.
            ->tap(fn ($q) => \App\Support\LockedArea::exclude($q, null, $userId, 'note', 'personal_notes.id', 'personal_notes.user_id'))
            ->when($section !== 'note', fn ($q) => $q->where('section', $section))
            ->orderByDesc('pinned')->orderByDesc('updated_at')->limit(8)->get(['section', 'title', 'body']);
        if ($rows->isEmpty()) {
            return ['text' => 'You have no notes there.', 'data' => ['notes' => []]];
        }

        return ['text' => "Your latest notes:\n".$rows->map(fn ($n) => '- '.Str::limit(($n->title ? $n->title.': ' : '').$n->body, 120))->implode("\n"), 'data' => ['notes' => $rows->all()]];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function contacts(string $userId, string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['text' => 'Who should I look for? For example: find a contact Jane.', 'data' => []];
        }
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($query)).'%';
        $rows = DB::table('crm_contacts')->where('user_id', $userId)->whereNull('deleted_at')
            ->where(fn ($w) => $w->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(organization) like ?', [$like])->orWhereRaw('lower(email) like ?', [$like]))
            ->orderBy('name')->limit(8)->get(['name', 'organization', 'email', 'phone']);
        if ($rows->isEmpty()) {
            return ['text' => "No contact matches \"{$query}\".", 'data' => ['contacts' => []]];
        }

        return ['text' => $rows->map(fn ($c) => '- '.$c->name.($c->organization ? ", {$c->organization}" : '').($c->email ? " <{$c->email}>" : '').($c->phone ? " {$c->phone}" : ''))->implode("\n"), 'data' => ['contacts' => $rows->all()]];
    }
}
