<?php

namespace App\Services\Account;

use App\Services\Dav\ICalendar;
use App\Services\Dav\VCard;
use App\Services\Media\PersonalMediaFolder;
use App\Services\Messages\DirectMessages;
use App\Services\Messages\MessagePrivacy;
use App\Services\Routines\Routines;
use App\Services\Signing\SignatureRequests;
use App\Support\SecretVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Lane account-close-export (W-0651): what goes into a person's data export.
 *
 * Each section reads only the person's own rows: rows the person wrote (user_id is the person),
 * labels the person owns, and the conversations the person is a member of (the person's own copy
 * of a shared thread). It never reads another person's private rows, a secret of a credential, a
 * password, a key, a token or a ballot. A column whose name says it holds such a value is left out
 * of every row.
 *
 * The files of the person (message attachments they can read, household files they added, files
 * of their own posts, and their media folder when asked) are listed apart by files(). The archive
 * job copies them in bounded batches.
 */
class ExportSections
{
    /** The sections in the order the job writes them. */
    public const SECTIONS = ['profile', 'notes', 'contacts', 'calendar', 'tasks', 'messages', 'routines', 'labels', 'assistant', 'timers', 'settings', 'connections', 'households', 'archive', 'signatures'];

    /** A column whose name matches this holds a secret or a key. It is never exported. */
    private const SECRET_COLUMN = '/(hash|cipher|secret|token|password|wrapped|sealed|^key$|_key$|^hint$|remember)/i';

    /** Tables of a person's own settings: one row for the person, keyed by user_id. */
    private const SETTINGS_TABLES = ['timer_settings', 'assistant_memory_settings', 'notification_settings', 'display_settings', 'media_library_items', 'map_choices'];

    /** The plain-language line for each file of the readme. */
    public const README = [
        'profile.json' => 'Your name, email address, time zone and when the account was made.',
        'notes/notes.json' => 'Your notes.',
        'contacts/contacts.vcf' => 'Your contacts as vCard. Most phone and mail apps can import this file.',
        'contacts/contacts.json' => 'Your contacts, with your notes and follow-ups about each one.',
        'calendar/calendar.ics' => 'Your events as iCalendar. Most calendar apps can import this file.',
        'calendar/calendar.json' => 'Your calendars, your events and your available hours.',
        'tasks/tasks.json' => 'Your task lists, your tasks, and the history of your tasks.',
        'messages/conversations.json' => 'The conversations you are in, with who is in each one.',
        'messages/<conversation>.json' => 'The messages of one conversation, oldest first.',
        'messages/bridged/chats.json' => 'Your chats of WhatsApp, Signal, Telegram and Discord that stand on this box.',
        'messages/bridged/<chat>.json' => 'The messages of one of those chats, oldest first.',
        'messages/mail.json' => 'The mail the box keeps for you, and your drafts.',
        'routines/routines.json' => 'Your routines and their recent runs.',
        'labels/labels.json' => 'Your labels, tags and projects, and what each one is on.',
        'assistant/assistant.json' => 'What you said to the assistant, its answers, and what it remembers about you.',
        'timers/timers.json' => 'Your timers and alarms.',
        'settings/settings.json' => 'Your own settings.',
        'connections/connections.json' => 'The outside services you connected, your stored keys by name, and your devices. No secret is in this file.',
        'connections/outside_money.json' => 'The balances and transactions this box read from your banks and exchanges, when you connected one.',
        'households/households.json' => 'The households you are in and your role in each.',
        'posts/archive.json' => 'The posts you brought in from other platforms, with their original dates.',
        'posts/ads.json' => 'The paid ads you made for your posts, with their totals and results, and the last figures of your posts on other platforms.',
        'posts/open-profile.json' => 'Your open profile, the outside accounts that follow it, and the accounts and servers you block. The signing key is not in this file.',
        'signatures/signatures.json' => 'The documents you signed with a signing program, and the SHA-256 of each file. The PDFs are in files/signatures.',
        'files/index.json' => 'Every file in the files folder, where it came from, and its size.',
        'files/' => 'Your files: message attachments, files you added to a household, files of your posts and of your archive, and your media when you chose it.',
    ];

    public function __construct(private readonly PersonalMediaFolder $media) {}

    /**
     * The files of one section, as path in the archive => text.
     *
     * @return array<string, string>
     */
    public function build(string $section, string $userId): array
    {
        return match ($section) {
            'profile' => ['profile.json' => self::json($this->profile($userId))],
            'notes' => ['notes/notes.json' => self::json($this->rows('personal_notes', fn ($q) => $q->where('user_id', $userId)))],
            'contacts' => $this->contacts($userId),
            'calendar' => $this->calendar($userId),
            'tasks' => ['tasks/tasks.json' => self::json([
                'lists' => $this->rows('task_projects', fn ($q) => $q->where('user_id', $userId)),
                'tasks' => $this->rows('personal_tasks', fn ($q) => $q->where('user_id', $userId)),
                'waits' => $this->rows('task_dependencies', fn ($q) => $q->whereIn('task_id', fn ($s) => $s->from('personal_tasks')->select('id')->where('user_id', $userId))),
                'history' => $this->rows('task_history', fn ($q) => $q->whereIn('task_id', fn ($s) => $s->from('personal_tasks')->select('id')->where('user_id', $userId))),
            ])],
            'messages' => $this->messages($userId),
            'routines' => ['routines/routines.json' => self::json($this->routines($userId))],
            'labels' => ['labels/labels.json' => self::json($this->labels($userId))],
            'assistant' => ['assistant/assistant.json' => self::json([
                'conversations' => $this->rows('assistant_conversations', fn ($q) => $q->where('user_id', $userId)),
                'messages' => $this->rows('assistant_messages', fn ($q) => $q->where('user_id', $userId)),
                // W-1113: a summary of a shared conversation holds the words of other people, so it is not in here. What the person said there is.
                'summaries' => $this->rows('assistant_conversation_summaries', fn ($q) => $q->where('user_id', $userId)->whereIn('conversation_id', fn ($s) => $s->from('assistant_conversations')->select('id')->where('user_id', $userId))),
                'assistants' => $this->rows('assistants', fn ($q) => $q->where('owner_kind', 'person')->where('owner_id', $userId)),
                'assistant_memories' => $this->assistantMemories($userId),
                'assistant_marks' => $this->rows('assistant_marks', fn ($q) => $q->where('user_id', $userId)),
                // W-1113: the assistants the person put into rooms, and the person's own yes, no and requests there.
                'room_assistants' => $this->rows('room_assistants', fn ($q) => $q->where('user_id', $userId)),
                'room_assistant_agreements' => $this->rows('room_assistant_agreements', fn ($q) => $q->where('user_id', $userId)),
                'room_assistant_requests' => $this->rows('room_assistant_turns', fn ($q) => $q->where('user_id', $userId)),
                'questions' => $this->rows('assistant_questions', fn ($q) => $q->where('user_id', $userId)),
                'memories' => $this->rows('assistant_memories', fn ($q) => $q->where('user_id', $userId)),
            ])],
            'timers' => ['timers/timers.json' => self::json($this->rows('person_timers', fn ($q) => $q->where('user_id', $userId)))],
            'settings' => ['settings/settings.json' => self::json($this->settings($userId))],
            // W-1114: with the groups of organizations the person is in, and the Discord account they linked there.
            'connections' => ['connections/connections.json' => self::json($this->connections($userId)), 'connections/organization-groups.json' => self::json([
                'groups' => $this->rows('org_group_members', fn ($q) => $q->where('user_id', $userId)),
                'discord' => $this->rows('org_discord_members', fn ($q) => $q->where('user_id', $userId)->select(['id', 'organization_id', 'discord_user_id', 'created_at'])),
            ])] + $this->outsideMoney($userId),
            'households' => ['households/households.json' => self::json($this->households($userId))],
            // W-1114: the archive of own posts from other platforms.
            'archive' => ['posts/archive.json' => self::json([
                'posts' => $this->rows('outside_archive_posts', fn ($q) => $q->where('owner_type', 'user')->where('owner_id', $userId)),
                'files' => $this->rows('outside_archive_media', fn ($q) => $q->where('owner_type', 'user')->where('owner_id', $userId)),
            ]), 'posts/ads.json' => self::json([
                'ads' => $this->rows('outside_ad_campaigns', fn ($q) => $q->where('owner_type', 'user')->where('owner_id', $userId)),
                'figures' => $this->rows('outside_post_figures', fn ($q) => $q->where('owner_type', 'user')->where('owner_id', $userId)),
            ]), 'posts/open-profile.json' => self::json([
                'profile' => $this->rows('open_social_profiles', fn ($q) => $q->where('owner_type', 'user')->where('owner_id', $userId)->whereNull('ended_at')
                    ->select(['id', 'handle', 'base', 'about', 'approve', 'choose', 'picture', 'since', 'created_at'])),
                'followers' => $this->rows('open_social_followers', fn ($q) => $q->where('state', '!=', 'left')->whereIn('profile_id', self::openProfile($userId))->select(['id', 'actor', 'name', 'address', 'state', 'created_at'])),
                'blocks' => $this->rows('open_social_blocks', fn ($q) => $q->whereIn('profile_id', self::openProfile($userId))->select(['id', 'kind', 'value', 'created_at'])),
            ])],
            'signatures' => ['signatures/signatures.json' => self::json(app(SignatureRequests::class)->export($userId)['rows'])],
            default => [],
        };
    }

    private static function openProfile(string $userId): \Closure
    {
        return fn ($s) => $s->from('open_social_profiles')->select('id')->where('owner_type', 'user')->where('owner_id', $userId)->whereNull('ended_at');
    }

    /**
     * The person's files, one entry each: the full path on this box, the path in the archive, the
     * size and where the file came from. The media folder is read up to a set number of entries.
     *
     * @return list<array{from: string, abs: string, name: string, bytes: int}>
     */
    public function files(string $userId, bool $includeMedia): array
    {
        $out = [];
        $conversations = $this->conversationIds($userId);
        if ($conversations !== [] && Schema::hasTable('dm_attachments')) {
            $disk = DirectMessages::disk();
            foreach (array_chunk($conversations, 200) as $ids) {
                foreach (DB::table('dm_attachments')->whereIn('conversation_id', $ids)->orderBy('id')->cursor() as $f) {
                    $out[] = $this->diskEntry('message', $disk, (string) $f->path, 'files/messages/'.$f->conversation_id.'/'.$f->id.'-'.self::safe((string) $f->name), (int) $f->bytes);
                }
            }
        }
        if (Schema::hasTable('household_files')) {
            $disk = (string) config('household.files.disk', 'local');
            foreach (DB::table('household_files')->where('user_id', $userId)->whereNull('deleted_at')->orderBy('id')->cursor() as $f) {
                $out[] = $this->diskEntry('household', $disk, (string) $f->path, 'files/household/'.$f->household_id.'/'.$f->id.'-'.self::safe((string) $f->name), (int) $f->bytes);
            }
        }
        if (Schema::hasTable('feed_post_files')) {
            $disk = (string) config('posts.files.disk', 'local');
            foreach (DB::table('feed_post_files')->where('user_id', $userId)->whereNull('deleted_at')->orderBy('id')->cursor() as $f) {
                $out[] = $this->diskEntry('post', $disk, (string) $f->path, 'files/posts/'.$f->post_id.'/'.$f->id.'-'.self::safe((string) $f->name), (int) $f->bytes);
            }
        }
        if (Schema::hasTable('outside_archive_media')) {
            $disk = (string) config('outside_archive.disk', 'local');
            foreach (DB::table('outside_archive_media')->where('owner_type', 'user')->where('owner_id', $userId)->where('state', 'kept')->orderBy('id')->cursor() as $f) {
                $out[] = $this->diskEntry('archive', $disk, (string) $f->path, 'files/archive/'.$f->platform.'/'.$f->post_id.'/'.$f->id.'-'.self::safe((string) $f->name), (int) $f->bytes);
            }
        }
        foreach (app(SignatureRequests::class)->export($userId)['files'] as $f) {
            $out[] = $this->diskEntry('signature', $f['disk'], $f['path'], 'files/signatures/'.$f['name'], $f['bytes']);
        }
        if ($includeMedia) {
            array_push($out, ...$this->mediaFiles($userId));
        }

        return array_values(array_filter($out, fn ($e) => $e['abs'] !== ''));
    }

    // ── Sections ─────────────────────────────────────────────────────────────────────────────

    /** W-1113: the memories of the person's own named assistants, opened. The person asked for their own data. @return list<array<string, mixed>> */
    private function assistantMemories(string $userId): array
    {
        if (! Schema::hasTable('assistant_session_memories')) {
            return [];
        }
        $out = [];
        foreach (DB::table('assistants')->where('owner_kind', 'person')->where('owner_id', $userId)->whereNull('deleted_at')->orderBy('id')->pluck('id') as $id) {
            foreach (app(\App\Services\Assistant\Sessions\SessionMemories::class)->all((string) $id) as $m) {
                $out[] = ['assistant_id' => (string) $id] + array_diff_key($m, ['made_by' => 1]);
            }
        }

        return $out;
    }

    private function profile(string $userId): array
    {
        $u = DB::table('users')->where('id', $userId)->first();
        if ($u === null) {
            return [];
        }
        $keep = ['id', 'name', 'display_name', 'email', 'timezone', 'locale', 'status', 'created_at'];

        return array_intersect_key((array) $u, array_flip($keep));
    }

    /** @return array<string, string> */
    private function contacts(string $userId): array
    {
        $contacts = $this->rows('crm_contacts', fn ($q) => $q->where('user_id', $userId));
        $cards = '';
        foreach ($contacts as $c) {
            $cards .= (string) rescue(fn () => VCard::render((object) $c, null, false, (string) $c['id']), '', false);
        }

        return [
            'contacts/contacts.vcf' => $cards,
            'contacts/contacts.json' => self::json([
                'contacts' => $contacts,
                'notes' => $this->rows('crm_notes', fn ($q) => $q->where('user_id', $userId)),
                'follow_ups' => $this->rows('crm_followups', fn ($q) => $q->where('user_id', $userId)),
            ]),
        ];
    }

    /** @return array<string, string> */
    private function calendar(string $userId): array
    {
        $events = $this->rows('personal_events', fn ($q) => $q->where('user_id', $userId));
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//CGA//Data export//EN\r\nCALSCALE:GREGORIAN\r\n";
        foreach ($events as $e) {
            $one = (string) rescue(fn () => ICalendar::render((object) $e, null, false, (string) $e['id']), '', false);
            if (preg_match('/BEGIN:VEVENT\r?\n.*?END:VEVENT\r?\n?/s', $one, $m)) {
                $ics .= rtrim($m[0], "\r\n")."\r\n";
            }
        }
        $ics .= "END:VCALENDAR\r\n";

        return [
            'calendar/calendar.ics' => $ics,
            'calendar/calendar.json' => self::json([
                'calendars' => $this->rows('personal_calendars', fn ($q) => $q->where('user_id', $userId)),
                'events' => $events,
                'available_hours' => $this->rows('availability_rules', fn ($q) => $q->where('user_id', $userId)),
            ]),
        ];
    }

    /** @return array<string, string> */
    private function messages(string $userId): array
    {
        $out = [];
        $list = [];
        $ids = $this->conversationIds($userId);
        $privacy = rescue(fn () => app(MessagePrivacy::class), null, false);
        foreach ($ids as $cid) {
            $c = DB::table('dm_conversations')->where('id', $cid)->first(['id', 'kind', 'title', 'mode', 'created_at']);
            if ($c === null) {
                continue;
            }
            // Members are named by the label the conversation shows. No email address of another person is written.
            $members = DB::table('dm_members')->where('conversation_id', $cid)->orderBy('created_at')->limit(500)->get(['label', 'role', 'left_at'])->map(fn ($m) => (array) $m)->all();
            $list[] = ['id' => (string) $c->id, 'kind' => $c->kind, 'title' => $c->title, 'created_at' => $c->created_at, 'members' => $members];
            $messages = [];
            // W-0504: the copy holds what the person reads in the conversation. Under the rule "from joining" that starts at the time the person joined.
            $mine = DB::table('dm_members')->where('conversation_id', $cid)->where('user_id', $userId)->whereNull('left_at')->first();
            $after = $mine !== null ? app(\App\Services\Rooms\RoomRules::class)->conversationFloor($c, $mine) : PHP_INT_MAX;
            foreach (DB::table('dm_messages')->where('conversation_id', $cid)->whereNull('deleted_at')->where('seq', '>', $after)->orderBy('seq')->cursor() as $m) {
                // The same opening as MessagePrivacy::open. It is used directly when that service cannot start here.
                $body = $privacy !== null ? (string) rescue(fn () => $privacy->open((string) $cid, $m->body_sealed), '', false)
                    : ($m->body_sealed ? (string) (SecretVault::open('dm:'.$cid, (string) $m->body_sealed) ?? '') : '');
                $messages[] = ['seq' => (int) $m->seq, 'from' => (string) $m->sender_label, 'mine' => (string) $m->sender_user_id === $userId,
                    'kind' => (string) $m->kind, 'body' => $body, 'at' => $m->created_at];
            }
            $out['messages/'.$cid.'.json'] = self::json($messages);
        }
        $out['messages/conversations.json'] = self::json($list);
        // W-1118: the chats of WhatsApp, Signal, Telegram and Discord that stand on this box.
        if (Schema::hasTable('bridge_chats')) {
            $bridged = [];
            foreach (DB::table('bridge_chats')->where('user_id', $userId)->orderBy('id')->cursor() as $c) {
                $names = DB::table('bridge_members')->where('chat_id', $c->id)->pluck('name', 'mxid')->all();
                $bridged[] = ['id' => (string) $c->id, 'service' => $c->service, 'kind' => $c->kind, 'title' => $c->title, 'members' => array_values(array_filter($names))];
                $messages = [];
                foreach (DB::table('bridge_messages')->where('chat_id', $c->id)->whereNull('removed_at')->orderBy('at_ms')->orderBy('id')->cursor() as $m) {
                    $messages[] = ['from' => $names[$m->sender] ?? '', 'mine' => $m->direction === 'out', 'kind' => $m->kind, 'body' => (string) SecretVault::open('bridge:'.$c->id, (string) $m->body_sealed),
                        'file' => json_decode((string) $m->media, true)['name'] ?? null, 'at' => \Illuminate\Support\Carbon::createFromTimestampMs((int) $m->at_ms)->toIso8601String()];
                }
                $out['messages/bridged/'.$c->id.'.json'] = self::json($messages);
            }
            $out['messages/bridged/chats.json'] = self::json($bridged);
        }
        $out['messages/mail.json'] = self::json([
            'mail' => $this->rows('mail_messages', fn ($q) => $q->where('user_id', $userId)),
            'drafts' => $this->rows('mail_drafts', fn ($q) => $q->where('user_id', $userId)),
        ]);

        return $out;
    }

    private function routines(string $userId): array
    {
        $routines = [];
        if (Schema::hasTable('routines')) {
            foreach (DB::table('routines')->where('user_id', $userId)->whereNull('deleted_at')->orderBy('id')->cursor() as $r) {
                // The routine file the routine page exports. A routine that file cannot read is written as its row.
                $routines[] = rescue(fn () => app(Routines::class)->export($userId, (string) $r->id), null, false) ?? self::clean((array) $r);
            }
        }

        return ['routines' => $routines, 'runs' => $this->rows('routine_runs', fn ($q) => $q->where('user_id', $userId))];
    }

    private function labels(string $userId): array
    {
        $labels = $this->rows('labels', fn ($q) => $q->where('owner_type', 'user')->where('owner_id', $userId));
        $ids = array_column($labels, 'id');
        $items = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            array_push($items, ...$this->rows('label_items', fn ($q) => $q->whereIn('label_id', $chunk)));
        }

        return ['labels' => $labels, 'items' => $items];
    }

    private function settings(string $userId): array
    {
        $out = [];
        foreach (self::SETTINGS_TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'user_id')) {
                $out[$table] = $this->rows($table, fn ($q) => $q->where('user_id', $userId));
            }
        }

        return $out;
    }

    /** Connections by name only. No secret, no key, no token, and not the last letters of a secret. */
    private function connections(string $userId): array
    {
        $pick = fn (array $rows, array $keep) => array_map(fn ($r) => array_intersect_key($r, array_flip($keep)), $rows);
        $owned = Schema::hasTable('user_secrets') && Schema::hasColumn('user_secrets', 'owner_id')
            ? $this->rows('user_secrets', fn ($q) => $q->where('owner_type', 'user')->where('owner_id', $userId)) : [];
        $grants = [];
        foreach (array_chunk(array_column($owned, 'id'), 200) as $chunk) {
            array_push($grants, ...$this->rows('credential_grants', fn ($q) => $q->whereIn('credential_id', $chunk)));
        }

        return [
            'services' => $pick($this->rows('user_integrations', fn ($q) => $q->where('user_id', $userId)), ['provider', 'enabled', 'last_status', 'last_checked_at', 'created_at']),
            'stored_keys' => $pick($owned, ['id', 'name', 'provider', 'kind', 'expires_at', 'created_at']),
            'shared_with' => $pick($grants, ['credential_id', 'grantee_type', 'grantee_id', 'uses', 'expires_at', 'revoked_at', 'created_at']),
            'app_keys' => $pick($this->rows('api_keys', fn ($q) => $q->where('user_id', $userId)), ['name', 'scopes', 'last_used_at', 'expires_at', 'revoked_at', 'created_at']),
            'passkeys' => $pick($this->rows('user_passkeys', fn ($q) => $q->where('user_id', $userId)), ['name', 'last_used_at', 'created_at']),
            'devices' => $pick($this->rows('device_pairings', fn ($q) => $q->where('user_id', $userId)), ['name', 'kind', 'status', 'allowed', 'paired_at', 'removed_at']),
        ];
    }

    /** What the box read from the person's banks and exchanges (W-1117). No file when there is nothing. */
    private function outsideMoney(string $userId): array
    {
        $accounts = $this->rows('outside_money_accounts', fn ($q) => $q->where('owner_type', 'user')->where('owner_id', $userId));
        if ($accounts === []) {
            return [];
        }

        return ['connections/outside_money.json' => self::json(['accounts' => $accounts,
            'transactions' => $this->rows('outside_money_transactions', fn ($q) => $q->whereIn('money_account_id', array_column($accounts, 'id')))])];
    }

    private function households(string $userId): array
    {
        if (! Schema::hasTable('household_members') || ! Schema::hasTable('households')) {
            return [];
        }

        return DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')
            ->where('m.user_id', $userId)->orderBy('m.created_at')->limit(500)
            ->get(['h.id', 'h.name', 'm.role', 'm.status', 'm.created_at'])->map(fn ($r) => (array) $r)->all();
    }

    // ── Reading ──────────────────────────────────────────────────────────────────────────────

    /** The conversations the person is a member of now. */
    private function conversationIds(string $userId): array
    {
        if (! Schema::hasTable('dm_members') || ! Schema::hasTable('dm_messages')) {
            return [];
        }

        return DB::table('dm_members')->where('user_id', $userId)->whereNull('left_at')->orderBy('conversation_id')->pluck('conversation_id')->map(fn ($v) => (string) $v)->all();
    }

    /**
     * The rows of one table that the filter selects, with secret columns left out. A missing table
     * reads as no rows. A row removed softly is left out.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $table, callable $where): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }
        $q = DB::table($table);
        $where($q);
        if (Schema::hasColumn($table, 'deleted_at')) {
            $q->whereNull('deleted_at');
        }
        if (Schema::hasColumn($table, 'id')) {
            $q->orderBy('id');
        }
        $out = [];
        foreach ($q->cursor() as $row) {
            $out[] = self::clean((array) $row);
        }

        return $out;
    }

    /** One row with every secret column left out. A text that holds JSON is read as JSON. */
    public static function clean(array $row): array
    {
        $out = [];
        foreach ($row as $k => $v) {
            if (preg_match(self::SECRET_COLUMN, (string) $k)) {
                continue;
            }
            if (is_string($v) && $v !== '' && ($v[0] === '{' || $v[0] === '[')) {
                $decoded = json_decode($v, true);
                $v = json_last_error() === JSON_ERROR_NONE ? $decoded : $v;
            }
            $out[$k] = $v;
        }

        return $out;
    }

    /** @return array{from: string, abs: string, name: string, bytes: int} */
    private function diskEntry(string $from, string $disk, string $path, string $name, int $bytes): array
    {
        $abs = (string) rescue(fn () => Storage::disk($disk)->path($path), '', false);

        return ['from' => $from, 'abs' => $abs, 'name' => $name, 'bytes' => max(0, $bytes)];
    }

    /** @return list<array{from: string, abs: string, name: string, bytes: int}> */
    private function mediaFiles(string $userId): array
    {
        $root = rescue(fn () => $this->media->root($userId), null, false);
        if ($root === null) {
            return [];
        }
        $out = [];
        $read = 0;
        $limit = max(100, (int) config('account.export.media_entries', 20000));
        $stack = [''];
        while ($stack !== [] && $read < $limit) {
            $rel = array_pop($stack);
            $dir = $rel === '' ? $root : $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $names = @scandir($dir) ?: [];
            sort($names, SORT_STRING);
            $folders = [];
            foreach ($names as $entry) {
                if ($entry === '.' || $entry === '..' || $entry[0] === '.' || ++$read > $limit) {
                    continue;
                }
                $full = $dir.DIRECTORY_SEPARATOR.$entry;
                if (is_link($full)) {
                    continue;
                }
                $child = ltrim($rel.'/'.$entry, '/');
                if (is_dir($full)) {
                    $folders[] = $child;
                } elseif (is_file($full)) {
                    $out[] = ['from' => 'media', 'abs' => $full, 'name' => 'files/media/'.$child, 'bytes' => (int) filesize($full)];
                }
            }
            array_push($stack, ...array_reverse($folders));
        }

        return $out;
    }

    /** A plain file name: no folder marks and no leading dot. */
    private static function safe(string $name): string
    {
        $name = (string) preg_replace('/[^\p{L}\p{N} ._()\-,&+]+/u', '_', basename(str_replace('\\', '/', $name)));
        $name = trim(ltrim($name, '.'), ' _');

        return $name === '' ? 'file' : mb_substr($name, 0, 120);
    }

    public static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
