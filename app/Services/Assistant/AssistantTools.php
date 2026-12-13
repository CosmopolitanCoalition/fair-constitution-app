<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-0523 - the tools the assistant can run today. Each reads or writes only the signed-in
 * person's own rows. The permission check (AssistantAccess) runs before any handler.
 * The briefing is composed by AssistantService from the other tools, each checked on its own.
 * The tool catalog (ToolCatalog) lists more tools. A tool with no handler here is "not built".
 */
class AssistantTools
{
    private const HANDLERS = ['agenda', 'inbox_summary', 'tasks', 'contacts', 'journal', 'server_status', 'briefing', 'schedule'];

    /**
     * What is missing before a tool can run, as a sentence to say, or null when the arguments are complete.
     * Asked before an approval request is filed, so the person never approves an empty action.
     *
     * @param  array<string, mixed>  $args
     */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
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
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function shared(string $householdId, string $toolId): array
    {
        $all = app(\App\Services\Household\SharedDisplay::class)->shared($householdId);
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

    /** @return list<string> the ids of the tools that have a handler here */
    public static function ids(): array
    {
        return self::HANDLERS;
    }

    public static function has(string $toolId): bool
    {
        return in_array($toolId, self::HANDLERS, true);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args = []): array
    {
        return match ($toolId) {
            'agenda' => $this->agenda($userId, (int) ($args['days'] ?? 7)),
            'inbox_summary' => $this->inbox($userId),
            'tasks' => $this->tasks($userId, (string) ($args['action'] ?? 'list'), (string) ($args['title'] ?? '')),
            'contacts' => $this->contacts($userId, (string) ($args['query'] ?? '')),
            'journal' => $this->journal($userId, (string) ($args['action'] ?? 'add'), (string) ($args['section'] ?? 'note'), (string) ($args['body'] ?? '')),
            'server_status' => ['text' => app(HostHealth::class)->sentence(), 'data' => app(HostHealth::class)->snapshot()],
            'schedule' => $this->schedule($userId, $args),
            default => ['text' => 'That tool is not built yet.', 'data' => []],
        };
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function agenda(string $userId, int $days): array
    {
        $days = max(1, min(31, $days));
        $rows = DB::table('personal_events')->where(fn ($w) => $w->where('user_id', $userId)->orWhereIn('calendar_id', app(\App\Services\Household\Households::class)->shared($userId, 'personal_calendars')))->whereNull('deleted_at')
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
    private function tasks(string $userId, string $action, string $title): array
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

            return ['text' => 'Added the task: '.Str::limit($title, 240, '').'.', 'data' => ['task_id' => $id]];
        }
        $rows = DB::table('personal_tasks')->where(fn ($w) => $w->where('user_id', $userId)->orWhereIn('project_id', app(\App\Services\Household\Households::class)->shared($userId, 'task_projects')))->whereNull('deleted_at')->where('status', 'open')
            ->orderByRaw('due_at is null')->orderBy('due_at')->orderBy('priority')->limit(15)->get(['title', 'due_at']);
        if ($rows->isEmpty()) {
            return ['text' => 'You have no open tasks.', 'data' => ['tasks' => []]];
        }

        return ['text' => "Your open tasks:\n".$rows->map(fn ($t) => '- '.$t->title.($t->due_at ? ' (due '.date('j M', strtotime((string) $t->due_at)).')' : ''))->implode("\n"), 'data' => ['tasks' => $rows->all()]];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function journal(string $userId, string $action, string $section, string $body): array
    {
        $section = in_array($section, ['note', 'backlog', 'idea', 'scratch', 'decision'], true) ? $section : 'note';
        if ($action === 'add') {
            $body = trim($body);
            if ($body === '') {
                return ['text' => 'Tell me what the note should say. For example: take a note call the dentist.', 'data' => []];
            }
            $id = (string) Str::uuid();
            DB::table('personal_notes')->insert(['id' => $id, 'user_id' => $userId, 'section' => $section, 'body' => Str::limit($body, 20000, ''), 'created_at' => now(), 'updated_at' => now()]);

            return ['text' => 'Saved to '.['note' => 'your notes', 'backlog' => 'the backlog', 'idea' => 'your ideas', 'scratch' => 'the scratch pad', 'decision' => 'your decisions'][$section].'.', 'data' => ['note_id' => $id]];
        }
        $rows = DB::table('personal_notes')->where(fn ($w) => $w->where('user_id', $userId)->orWhereIn('household_id', app(\App\Services\Household\Households::class)->ids($userId)))->whereNull('deleted_at')->where('status', 'active')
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
