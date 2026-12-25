<?php

namespace App\Services\Assistant;

use App\Support\SpokenTime;
use Illuminate\Support\Carbon;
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
        // Work row W-1117.
        'omy_read',
        // Lane personal-acts (W-0600).
        'pac_invite', 'pac_message', 'pac_post', 'pac_setting', 'pac_device',
        // Lane routines-tools (W-0601).
        'rtn_new_laws',
        // Lane ballot-path (W-0602).
        'blt_cast_ballot', 'blt_ballot_approve', 'blt_referendum_vote', 'blt_board_chair_vote',
        // Lane timers (W-0623).
        'tmr_timers',
        // Lane music-library (W-0621).
        'mus_find', 'mus_play', 'mus_control',
        // Lane content-tools (W-0640).
        'ctl_cut', 'ctl_translate', 'ctl_status', 'ctl_prepare',
        // Lane publish-tools (W-0647).
        'ptl_deck', 'ptl_drafts', 'ptl_schedule', 'ptl_queue',
        // Lane watches (W-0737).
        'wch_watches',
        // Lane network-voice (W-0738).
        'nvc_problems', 'nvc_ack', 'nvc_graph', 'nvc_ap',
        // Lane voice-join: screen layouts, tiles, back, undo and the mode.
        'vcj_layout', 'vcj_place', 'vcj_close', 'vcj_back', 'vcj_undo', 'vcj_mode',
        // Lane display (W-0741, W-0730): the USB drives and Bluetooth of the display box.
        'box_drives', 'box_bluetooth',
        // Lane routine-pack (W-0677).
        'rpk_routines',
        // Work row W-0915: mail, a text and a phone call. Each runs only after its approval card.
        'draft_mail', 'texts', 'phone',
        // Work row W-0677: one text through the person's own Telegram bot or WhatsApp number, after its approval card.
        'chn_send',
        // Work row W-0867.
        'flw_guide',
        // Work row W-0920.
        'bkp_status',
        // Rows W-0511, W-0513.
        'bkp_act',
        // Work row W-1116.
        'mpc_read', 'mpc_set', 'mpc_who',
        // Work row W-1111: ask for a change of the code of this box, and hear where it stands.
        'cdw_change',
        // W-1113: open, list, make and mark the named assistants.
        'ast_assistants',
        // Rows W-0779, W-0793.
        'mbd_status', 'mbd_get', 'mbd_stop',
        // Work row W-1116: the linked boxes.
        'msh_status', 'msh_check',
        // Rows W-0501, W-0539, W-0673: the mail line, the mail records, the names at home and the tunnel of this box.
        'nbx_status', 'nbx_mail_test', 'nbx_records', 'nbx_names_test', 'nbx_tunnel',
        // Row W-1112: the open ports of this box and its firewall.
        'nbx_ports', 'nbx_close', 'nbx_keep', 'nbx_open', 'nbx_port_reach',
        // Row W-1112: the private network between linked boxes.
        'pvn_state', 'pvn_serve', 'pvn_stop', 'pvn_join', 'pvn_leave', 'pvn_move', 'pvn_itself', 'pvn_enter', 'pvn_enter_stop', 'pvn_carry',
        // Row W-1112: the phones and computers of the household on it.
        'pvd_list', 'pvd_remove', 'pvd_exit', 'pvd_let',
        // Row W-1115: the signing program.
        'sgn_status', 'sgn_start', 'sgn_stop', 'sgn_test',
        // W-1118: the bridges to outside chats.
        'brg_status', 'brg_start', 'brg_stop', 'brg_accounts', 'brg_unlink', 'brg_call', 'brg_forget',
        // Lane follower-counts.
        'flc_followers',
        // W-1120: the open accounts of an organization.
        'obk_accounts', 'obk_write',
        // W-1120: the sign-up credits at outside services.
        'suc_where', 'suc_set',
        // W-1050: the toolkit requests. An act runs only after its approval card.
        'tkr_queue', 'tkr_act',
        // W-1114: the social media manager.
        'smm_archive', 'smm_figures', 'smm_ads', 'smm_profile', 'smm_rooms', 'smm_repost', 'smm_ad_start', 'smm_ad_stop',
        // Work row W-1108.
        'cnl_connections',
        // W-1109: the tasks of a numbered list of work.
        'tsk_list', 'tsk_change',
        // The phone assistant (W-0622): what callers wanted, and its switch.
        'pha_calls', 'pha_switch',
        // W-1037.
        'sit_status', 'sit_move',
        // W-1115: documents out for signature.
        'sgr_list', 'sgr_send', 'sgr_confirm', 'sgr_cancel',
        // Work row W-1119: the running parts of the call this person is in.
        'mtg_state', 'mtg_turn', 'mtg_voice',
    ];

    /** Lane locked-assistant (W-0608): what the running call may know about the person's locked area. Set by run(). */
    private ?Locked\LockedView $lock = null;

    /** Lane locked-assistant (W-0608): leaves the locked rows of one kind out of a query while the locked area is closed. */
    private function unlocked(\Illuminate\Database\Query\Builder $query, string $kind, string $column = 'id'): void
    {
        ($this->lock ?? Locked\LockedView::sealed(null))->apply($query, $kind, $column);
    }

    /**
     * Lane locked-assistant (W-0608): the answer of a read, after its rows are known. On the person's own
     * unlocked device the turn is marked when a locked row was read. Where the locked area is closed and
     * holds an item of these kinds, the answer says so in one plain sentence and names nothing.
     *
     * @param  array<string, string>  $kinds  the kind for each id column of the rows, for example ['id' => 'task', 'project_id' => 'task_list']
     * @param  iterable<object>  $rows
     */
    private function lockLine(string $text, array $kinds, iterable $rows = []): string
    {
        $lock = $this->lock ?? Locked\LockedView::sealed(null);
        foreach ($kinds as $column => $kind) {
            $ids = [];
            foreach ($rows as $row) {
                $ids[] = $row->{$column} ?? null;
            }
            $lock->saw($kind, $ids);
        }

        return $lock->holds(...array_values($kinds)) ? $text."\n".__(Locked\LockedAnswers::CLOSED) : $text;
    }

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
        // Lane content-tools (W-0640): the content tools check the project, the worker, the program and the values before the card.
        if (in_array($toolId, Content\ContentTools::TOOLS, true)) {
            return app(Content\ContentTools::class)->missing($userId, $toolId, $args);
        }
        // Lane publish-tools (W-0647): the deck and post tools check the project, the note, the accounts, the post and the time before the card.
        if (in_array($toolId, Publish\PublishTools::TOOLS, true)) {
            return app(Publish\PublishTools::class)->missing($userId, $toolId, $args);
        }
        // Work row W-0915: mail, a text and a call check the person, the address or number, the words and the line before the card.
        if (in_array($toolId, CommsTools::TOOLS, true)) {
            return app(CommsTools::class)->missing($userId, $toolId, $args);
        }
        // W-1037: the site to move is one the person edits.
        if (in_array($toolId, SiteTools::TOOLS, true)) {
            return app(SiteTools::class)->missing($userId, $toolId, $args);
        }
        // W-1115: the document, the right and the signers are checked before the card.
        if (in_array($toolId, \App\Services\Signing\SignatureTools::TOOLS, true)) {
            return app(\App\Services\Signing\SignatureTools::class)->missing($userId, $toolId, $args);
        }
        // Work row W-0677: the channel, the receiver, the words and the connection are checked before the card.
        if ($toolId === \App\Services\Outside\ChannelSend::TOOL) {
            return app(\App\Services\Outside\ChannelSend::class)->missing($userId, $args);
        }
        // Rows W-0511, W-0513: the owner right, the kind and how often are checked before the card.
        if ($toolId === \App\Services\Backup\SpokenBackups::TOOL) {
            return app(\App\Services\Backup\SpokenBackups::class)->missing($userId, $args);
        }
        // W-1116: every rule of a map choice is asked before the card.
        if ($toolId === \App\Services\Atlas\SpokenMapChoice::SET) {
            return app(\App\Services\Atlas\SpokenMapChoice::class)->missing($userId, $args);
        }
        // W-1114: the post, the places and the ad are checked before the card.
        if (in_array($toolId, Publish\SocialTools::TOOLS, true)) {
            return app(Publish\SocialTools::class)->missing($toolId, $args);
        }
        // W-1120: the accounts of an organization and the sign-up credits.
        if ($toolId === \App\Services\Organizations\Books\SpokenBooks::WRITE) {
            return app(\App\Services\Organizations\Books\SpokenBooks::class)->missing($userId, $args);
        }
        if ($toolId === \App\Services\Integrations\SpokenSignups::SET) {
            return app(\App\Services\Integrations\SpokenSignups::class)->missing($userId, $args);
        }
        // W-1050: the act and the request are checked before the card.
        if ($toolId === \App\Services\Sites\Toolkit\ToolkitTools::ACT) {
            return app(\App\Services\Sites\Toolkit\ToolkitTools::class)->missing($userId, $args);
        }
        if ($toolId !== 'nbx_status' && in_array($toolId, Network\BoxNameTools::TOOLS, true)) {
            return app(Network\BoxNameTools::class)->missing($userId, $toolId, $args);
        }
        if ($toolId !== 'nbx_ports' && in_array($toolId, Network\BoxPortTools::TOOLS, true)) {
            return app(Network\BoxPortTools::class)->missing($userId, $toolId, $args);
        }
        if ($toolId !== 'pvd_list' && in_array($toolId, Network\PersonalDeviceTools::TOOLS, true)) {
            return app(Network\PersonalDeviceTools::class)->missing($userId, $toolId, $args);
        }
        if ($toolId !== 'pvn_state' && in_array($toolId, Network\PrivateNetworkTools::TOOLS, true)) {
            return app(Network\PrivateNetworkTools::class)->missing($userId, $toolId, $args);
        }
        if (in_array($toolId, \App\Services\Signing\SigningTools::ACTS, true)) {
            return app(\App\Services\Signing\SigningTools::class)->missing($userId);
        }
        if (in_array($toolId, ['brg_start', 'brg_stop', 'brg_unlink', 'brg_call', 'brg_forget'], true)) {
            return app(Network\BridgeTools::class)->missing($userId, $toolId, $args);
        }
        if ($toolId !== 'schedule') {
            return null;
        }
        if (trim((string) ($args['title'] ?? '')) === '' || trim((string) ($args['starts_at'] ?? '')) === '') {
            return __('Tell me what to book and when. For example: book lunch with Sam on Friday at noon.');
        }
        try {
            $this->when($userId, (string) $args['starts_at']);
        } catch (\Throwable) {
            return __('I did not understand that time. Say the day and the hour.');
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
        $eventId = (string) Str::uuid();
        DB::table('personal_events')->insert([
            'id' => $eventId, 'user_id' => $userId, 'calendar_id' => $cal, 'title' => $title,
            'starts_at' => $start->utc()->format('Y-m-d H:i:s'), 'ends_at' => $end->utc()->format('Y-m-d H:i:s'),
            'location' => trim((string) ($args['location'] ?? '')) !== '' ? mb_substr(trim((string) $args['location']), 0, 200) : null,
            'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Lane wi-voice-state-card: the screen shows a card of the booked event, with Open and Undo.
        app(TurnResult::class)->made('event', $eventId, $title.', '.SpokenTime::date($start, 'D j M H:i'), (string) (DB::table('personal_calendars')->where('id', $cal)->value('name') ?: __('Calendar')));

        return ['text' => __('Booked: :title on :date at :date_2.', ['title' => $title, 'date' => SpokenTime::date($start, 'D j M'), 'date_2' => $start->format('H:i')]), 'data' => ['event_id' => $eventId]];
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
        // Lane locked-assistant (W-0608): a row that anybody locked is never told to a guest.
        $rows = ($permit->locked ?? Locked\LockedView::sealed(null))->strip(['agenda' => 'event', 'tasks' => 'task', 'journal' => 'note'][$toolId] ?? 'note', $rows);
        // An event of a calendar that anybody locked, and a task of a list that anybody locked, is not told either.
        // The holder of each row is read by the row ids, which are at most 50.
        $holder = ['agenda' => ['personal_events', 'calendar_id', 'calendar'], 'tasks' => ['personal_tasks', 'project_id', 'task_list']][$toolId] ?? null;
        if ($holder !== null && $rows->isNotEmpty()) {
            $ids = $rows->map(fn ($r) => (string) ($r->id ?? ''))->filter(fn ($id) => Str::isUuid($id))->values()->all();
            // When the holders cannot be read, no row is told.
            $of = rescue(fn () => $ids === [] ? [] : DB::table($holder[0])->whereIn('id', $ids)->limit(200)->pluck($holder[1], 'id')->all(), null, false);
            $rows = $of === null ? $rows->take(0) : ($permit->locked ?? Locked\LockedView::sealed(null))->stripHeld($holder[2], $rows, $of);
        }
        if ($rows->isEmpty()) {
            return ['text' => ['agenda' => __('Nothing is coming up on the shared calendar.'), 'tasks' => __('The shared lists have no open tasks.'), 'journal' => __('The household shares no notes.')][$toolId] ?? __('That is not shared with guests.'), 'data' => []];
        }

        return ['text' => match ($toolId) {
            'agenda' => __("The shared calendar:\n:list", ['list' => $rows->map(fn ($e) => '- '.SpokenTime::date(Carbon::parse((string) $e->starts_at), 'D j M H:i').'  '.$e->title.($e->location ? " ({$e->location})" : ''))->implode("\n")]),
            'tasks' => __("Open shared tasks:\n:list", ['list' => $rows->map(fn ($t) => '- '.self::dueLine($t))->implode("\n")]),
            default => __("Shared notes:\n:list", ['list' => $rows->map(fn ($n) => '- '.Str::limit(($n->title ? $n->title.': ' : '').$n->body, 120))->implode("\n")]),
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
        // Lane locked-assistant (W-0608): the handlers below leave locked rows out of their queries with this view.
        $this->lock = $permit->locked ?? Locked\LockedView::sealed($userId);

        // Lane connections-scopes (W-0509): every outside service a handler reaches opens its credential through
        // CredentialAccess with the named use "assistant_tools". A use the person did not give answers with the refusal.
        return \App\Services\Credentials\ServiceUses::forTool(fn () => match ($permit->toolId) {
            'agenda' => $this->agenda($userId, (int) ($args['days'] ?? 7), $permit->households),
            'inbox_summary' => $this->inbox($userId),
            'tasks' => $this->tasks($userId, (string) ($args['action'] ?? 'list'), (string) ($args['title'] ?? ''), $permit->households),
            'contacts' => $this->contacts($userId, (string) ($args['query'] ?? '')),
            'journal' => $this->journal($userId, (string) ($args['action'] ?? 'add'), (string) ($args['section'] ?? 'note'), (string) ($args['body'] ?? ''), $permit->households),
            'server_status' => ['text' => app(HostHealth::class)->sentence(), 'data' => app(HostHealth::class)->snapshot()],
            // Work row W-1108: the list of connections, and the answer later or no for one of them.
            'cnl_connections' => app(\App\Services\Integrations\SpokenConnections::class)->tool($userId, $args),
            // Work row W-0920: the backup status in words. Only the owner of the box hears it (BackupGuide::owns).
            // Work row W-1111: file a change request for the coding agent, or say where one stands. It approves and joins nothing.
            'ast_assistants' => app(Sessions\SpokenAssistants::class)->tool($userId, $args), // W-1113
            'cdw_change' => app(\App\Services\Admin\Code\SpokenCodeWork::class)->tool($userId, $args),
            'bkp_status' => ['text' => \App\Services\Flows\Box\BackupGuide::owns($userId)
                ? app(\App\Services\Flows\Box\BackupGuide::class)->words() : __(\App\Services\Flows\Box\BackupGuide::NOT_OWNER), 'data' => []],
            // Rows W-0511, W-0513: a backup now, its plan, a restore test, and the backup drive.
            'bkp_act' => app(\App\Services\Backup\SpokenBackups::class)->run($userId, $args),
            // Work row W-1116: how the person shows on the map. The change ran through an approval first.
            'mpc_read' => app(\App\Services\Atlas\SpokenMapChoice::class)->read($userId),
            'mpc_set' => app(\App\Services\Atlas\SpokenMapChoice::class)->run($userId, $args),
            'mpc_who' => app(\App\Services\Atlas\SpokenMapChoice::class)->who($userId, $args),
            'msh_status', 'msh_check' => app(\App\Services\Mesh\MeshStatusTools::class)->run($userId, $permit->toolId),
            // Rows W-0779, W-0793: the map data and the communities of Earth. The get and the stop ran through an approval first.
            'mbd_status', 'mbd_get', 'mbd_stop' => app(\App\Services\Node\MapDataTools::class)->run($userId, $permit->toolId),
            'nbx_status', 'nbx_mail_test', 'nbx_records', 'nbx_names_test', 'nbx_tunnel' => app(Network\BoxNameTools::class)->run($userId, $permit->toolId, $args),
            'nbx_ports', 'nbx_close', 'nbx_keep', 'nbx_open', 'nbx_port_reach' => app(Network\BoxPortTools::class)->run($userId, $permit->toolId, $args),
            'pvn_state', 'pvn_serve', 'pvn_stop', 'pvn_join', 'pvn_leave', 'pvn_move', 'pvn_itself', 'pvn_enter', 'pvn_enter_stop', 'pvn_carry' => app(Network\PrivateNetworkTools::class)->run($userId, $permit->toolId, $args),
            'pvd_list', 'pvd_remove', 'pvd_exit', 'pvd_let' => app(Network\PersonalDeviceTools::class)->run($userId, $permit->toolId, $args),
            'sgn_status', 'sgn_start', 'sgn_stop', 'sgn_test' => app(\App\Services\Signing\SigningTools::class)->run($userId, $permit->toolId),
            'brg_status', 'brg_start', 'brg_stop', 'brg_accounts', 'brg_unlink', 'brg_call', 'brg_forget' => app(Network\BridgeTools::class)->run($userId, $permit->toolId, $args),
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
            // Work row W-1117: the balances and transactions the box read from the person's banks and exchanges. There is no tool that acts on them.
            'omy_read' => app(\App\Services\Payments\Outside\SpokenOutsideMoney::class)->tool($userId, $args),
            // Lane personal-acts (W-0600): household invite, message, post, setting and home device. Each ran through an approval first.
            'pac_invite', 'pac_message', 'pac_post', 'pac_setting', 'pac_device' => app(PersonalActs::class)->run($userId, $permit->toolId, $args),
            // Lane routines-tools (W-0601): the newest laws in the places where the person is a resident.
            'rtn_new_laws' => app(\App\Services\Routines\CommunityReads::class)->newLaws($userId),
            // Lane ballot-path (W-0602): the ballot tools make a sealed ballot card. They cast nothing themselves.
            'blt_cast_ballot', 'blt_ballot_approve', 'blt_referendum_vote', 'blt_board_chair_vote' => app(BallotTools::class)->run($userId, $permit->toolId, $args),
            // Lane timers (W-0623): the person's own timers and alarms, from the person's words.
            'tmr_timers' => app(\App\Services\Timers\SpokenTimers::class)->tool($userId, $args),
            // Lane music-library (W-0621): find music, play it in a room, and control what plays there.
            'mus_find', 'mus_play', 'mus_control' => app(\App\Services\Music\MusicTools::class)->run($userId, $permit->toolId, $args),
            // Lane content-tools (W-0640): start a cut, a translation or a preparation after approval, or say where each video project stands.
            'ctl_cut', 'ctl_translate', 'ctl_status', 'ctl_prepare' => app(Content\ContentTools::class)->run($userId, $permit->toolId, $args),
            // Lane publish-tools (W-0647): build a deck, draft posts or set the time of a draft after approval, or read the post queue. Nothing is approved or sent here.
            'ptl_deck', 'ptl_drafts', 'ptl_schedule', 'ptl_queue' => app(Publish\PublishTools::class)->run($userId, $permit->toolId, $args),
            // Lane watches (W-0737): make, list and cancel the person's own watches, from the person's words.
            'wch_watches' => app(\App\Services\Watches\SpokenWatches::class)->tool($userId, $args),
            // Lane network-voice (W-0738): the open Zabbix problems, an acknowledgement from an approved card, a graph, and the access point of a device.
            'nvc_problems', 'nvc_ack', 'nvc_graph', 'nvc_ap' => app(Network\NetworkTools::class)->run($userId, $permit->toolId, $args),
            // Lane voice-join: the screen acts of the spoken commands, run by the same code (DisplayActs).
            'vcj_layout', 'vcj_place', 'vcj_close', 'vcj_back', 'vcj_undo', 'vcj_mode' => app(\App\Services\Display\DisplayActs::class)->run($userId, $permit->toolId, $args),
            // Lane display (W-0741, W-0730): the USB drives and Bluetooth of the display box, run by the code of the spoken commands (BoxTools).
            'box_drives', 'box_bluetooth' => app(\App\Services\Display\BoxTools::class)->run($userId, $permit->toolId, $args),
            // Lane routine-pack (W-0677): list the person's routines with how each one starts, or start one by its name.
            'rpk_routines' => app(\App\Services\Routines\Pack\RoutineStarter::class)->tool($userId, $args),
            // Work row W-0915: an approved mail goes to the outgoing mail, an approved text is sent, an approved call is dialled.
            'draft_mail', 'texts', 'phone' => app(CommsTools::class)->run($userId, $permit->toolId, $args),
            // Work row W-0677: an approved message goes out through the person's own Telegram bot or WhatsApp number.
            'chn_send' => app(\App\Services\Outside\ChannelSend::class)->run($userId, $args),
            // Work row W-0867: start or go on with a guide from the person's words (TypedGuides).
            'flw_guide' => $this->guide($userId, $args),
            // Lane follower-counts: the kept numbers of followers of the person's organizations or own connections.
            'flc_followers' => app(\App\Services\Followers\SpokenFollowers::class)->tool($userId, $args),
            // W-1120: what the person's organizations received and paid this year.
            'obk_accounts' => app(\App\Services\Organizations\Books\SpokenBooks::class)->tool($userId, $args),
            'obk_write' => app(\App\Services\Organizations\Books\SpokenBooks::class)->write($userId, $args),
            // W-1120: where to sign up at a service and who gets the credit, and one act on it from an approved card.
            'suc_where' => app(\App\Services\Integrations\SpokenSignups::class)->where($userId, $args),
            'suc_set' => app(\App\Services\Integrations\SpokenSignups::class)->write($userId, $args),
            // W-1050: the toolkit requests of the sites the person edits, and one act from an approved card.
            'smm_archive', 'smm_figures', 'smm_ads', 'smm_profile', 'smm_rooms', 'smm_repost', 'smm_ad_start', 'smm_ad_stop' => app(Publish\SocialTools::class)->run($userId, $permit->toolId, $args),
            'tkr_queue', 'tkr_act' => app(\App\Services\Sites\Toolkit\ToolkitTools::class)->run($userId, $permit->toolId, $args),
            // W-1109: read or change a task of a list by its number. The history names the assistant and the person.
            'tsk_list', 'tsk_change' => app(\App\Services\Tasks\SpokenWorkList::class)->tool($userId, $permit->toolId, $args),
            // The phone assistant (W-0622): the calls it answered, and its switch for the person's own numbers.
            'pha_calls', 'pha_switch' => app(\App\Services\Outside\SpokenPhoneAssistant::class)->tool($userId, $permit->toolId, $args),
            // W-1037: the state of the person's sites, or the file that moves one to another box (after approval).
            'sit_status', 'sit_move' => app(SiteTools::class)->run($userId, $permit->toolId, $args),
            // W-1115: the documents of the person, or one act on one of them (after approval).
            'sgr_list', 'sgr_send', 'sgr_confirm', 'sgr_cancel' => app(\App\Services\Signing\SignatureTools::class)->run($userId, $permit->toolId, $args),
            'mtg_state', 'mtg_turn', 'mtg_voice' => app(MeetingTools::class)->run($userId, $permit->toolId, $args),
            default => ['text' => __('That tool is not built yet.'), 'data' => []],
        });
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
            return ['text' => __('You are not an active member of an organization.'), 'data' => ['organizations' => []]];
        }

        return ['text' => __("You are a member of:\n:value", ['value' => implode("\n", array_map(fn ($n) => '- '.$n, $names))]), 'data' => ['organizations' => $names]];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function agenda(string $userId, int $days, array $households): array
    {
        $days = max(1, min(42, $days));
        $rows = DB::table('personal_events')->where(fn ($w) => $w->where('user_id', $userId)->orWhereIn('calendar_id', $this->sharedRows($userId, 'calendar', $households))->orWhereIn('id', $this->sharedRows($userId, 'event', $households)))->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')
            ->where('starts_at', '>=', now()->startOfDay())->where('starts_at', '<', now()->startOfDay()->addDays($days))
            // Lane locked-assistant (W-0608): a locked event, and every event of a locked calendar, is left out while the locked area is closed.
            ->tap(fn ($q) => $this->unlocked($q, 'event'))->tap(fn ($q) => $this->unlocked($q, 'calendar', 'calendar_id'))
            ->orderBy('starts_at')->limit($days > 14 ? 60 : 25)->get(['id', 'calendar_id', 'title', 'starts_at', 'location']);
        $lockKinds = ['id' => 'event', 'calendar_id' => 'calendar'];
        if ($rows->isEmpty()) {
            return ['text' => $this->lockLine(trans_choice('{1} Nothing is on your calendar today.|[2,*] Nothing is on your calendar for the next :days days.', $days, ['days' => $days]), $lockKinds), 'data' => ['events' => []]];
        }
        $lines = $rows->map(fn ($e) => '- '.SpokenTime::date(Carbon::parse((string) $e->starts_at), 'D j M H:i').'  '.$e->title.($e->location ? " ({$e->location})" : ''));

        return ['text' => $this->lockLine(__("Your calendar:\n:list", ['list' => $lines->implode("\n")]), $lockKinds, $rows), 'data' => ['events' => $rows->all()]];
    }

    /** One task of a list, with the day it is due when it has one. */
    private static function dueLine(object $t): string
    {
        return $t->due_at ? __(':title (due :date)', ['title' => $t->title, 'date' => SpokenTime::date(Carbon::parse((string) $t->due_at), 'j M')]) : (string) $t->title;
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function inbox(string $userId): array
    {
        $q = DB::table('mail_messages')->where('user_id', $userId)->whereNull('deleted_at');
        // Lane locked-assistant (W-0608): a locked message is not counted and not named while the locked area is closed.
        $this->unlocked($q, 'mail');
        $unread = (clone $q)->where('is_read', false)->count();
        $flagged = (clone $q)->where('is_flagged', true)->count();
        $latest = (clone $q)->where('is_read', false)->orderByDesc('received_at')->limit(3)->get(['id', 'from_name', 'subject']);
        $text = trans_choice('{1} You have :unread unread and :flagged flagged message.|[2,*] You have :unread unread and :flagged flagged messages.', (int) $flagged, ['unread' => $unread, 'flagged' => $flagged]);
        if ($latest->isNotEmpty()) {
            $text .= "\n".__("Newest unread:\n:list", ['list' => $latest->map(fn ($m) => '- '.($m->from_name ?: __('Unknown')).': '.($m->subject ?: __('(no subject)')))->implode("\n")]);
        }

        // On the person's own unlocked device a locked message that is named here marks the turn, so it is not stored in words.
        return ['text' => $this->lockLine($text, ['id' => 'mail'], $latest), 'data' => ['unread' => $unread, 'flagged' => $flagged]];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function tasks(string $userId, string $action, string $title, array $households): array
    {
        if ($action === 'add') {
            $title = trim($title);
            if ($title === '') {
                return ['text' => __('Tell me what the task is. For example: add a task buy milk.'), 'data' => []];
            }
            $id = (string) Str::uuid();
            DB::table('personal_tasks')->insert([
                'id' => $id, 'user_id' => $userId, 'title' => Str::limit($title, 240, ''), 'status' => 'open',
                'priority' => 3, 'created_at' => now(), 'updated_at' => now(),
            ]);
            app(\App\Services\Tasks\TaskBook::class)->log($id, null, \App\Services\Tasks\TaskActor::assistant($userId), [['f' => 'added']], null);
            app(\App\Services\Personal\ChangeFeed::class)->record($userId, 'task', $id, 'added');
            // Lane wi-voice-state-card: the screen shows a card of the new task, with Open and Undo.
            app(TurnResult::class)->made('task', $id, Str::limit($title, 240, ''), __('Tasks'));

            return ['text' => __('Added the task: :title.', ['title' => Str::limit($title, 240, '')]), 'data' => ['task_id' => $id]];
        }
        $rows = DB::table('personal_tasks')->where(fn ($w) => $w->where('user_id', $userId)->orWhereIn('project_id', $this->sharedRows($userId, 'task_list', $households)))->whereNull('deleted_at')->where('status', 'open')
            // Lane locked-assistant (W-0608): a locked task, and every task of a locked list, is left out while the locked area is closed.
            ->tap(fn ($q) => $this->unlocked($q, 'task'))->tap(fn ($q) => $this->unlocked($q, 'task_list', 'project_id'))
            ->orderByRaw('due_at is null')->orderBy('due_at')->orderBy('priority')->limit(15)->get(['id', 'project_id', 'title', 'due_at']);
        $lockKinds = ['id' => 'task', 'project_id' => 'task_list'];
        if ($rows->isEmpty()) {
            return ['text' => $this->lockLine(__('You have no open tasks.'), $lockKinds), 'data' => ['tasks' => []]];
        }

        return ['text' => $this->lockLine(__("Your open tasks:\n:list", ['list' => $rows->map(fn ($t) => '- '.self::dueLine($t))->implode("\n")]), $lockKinds, $rows), 'data' => ['tasks' => $rows->all()]];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function journal(string $userId, string $action, string $section, string $body, array $households): array
    {
        $section = in_array($section, ['note', 'backlog', 'idea', 'scratch', 'decision'], true) ? $section : 'note';
        if ($action === 'add') {
            $body = trim($body);
            if ($body === '') {
                return ['text' => __('Tell me what the note should say. For example: take a note call the dentist.'), 'data' => []];
            }
            $id = (string) Str::uuid();
            DB::table('personal_notes')->insert(['id' => $id, 'user_id' => $userId, 'section' => $section, 'body' => Str::limit($body, 20000, ''), 'created_at' => now(), 'updated_at' => now()]);
            app(\App\Services\Personal\ChangeFeed::class)->record($userId, 'note', $id, 'added');
            // Lane wi-voice-state-card: the screen shows a card of the new note, with Open and Undo.
            app(TurnResult::class)->made('note', $id, Str::limit($body, 240), ['note' => __('Notes'), 'backlog' => __('Backlog'), 'idea' => __('Ideas'), 'scratch' => __('Scratch pad'), 'decision' => __('Decisions')][$section]);

            return ['text' => ['note' => __('Saved to your notes.'), 'backlog' => __('Saved to the backlog.'), 'idea' => __('Saved to your ideas.'), 'scratch' => __('Saved to the scratch pad.'), 'decision' => __('Saved to your decisions.')][$section], 'data' => ['note_id' => $id]];
        }
        $rows = DB::table('personal_notes')->where(fn ($w) => $w->where('user_id', $userId)->orWhereIn('household_id', $households)->orWhereIn('id', $this->sharedRows($userId, 'note', $households)))->whereNull('deleted_at')->where('status', 'active')
            // Lane locked-area (W-0607): the assistant reads a locked note, or a note in a locked folder, only on the
            // person's own device after the second unlock. A note another person locked is never read.
            ->tap(fn ($q) => \App\Support\LockedArea::exclude($q, ($this->lock?->closed ?? true) ? null : request(), $userId, 'note', 'personal_notes.id', 'personal_notes.user_id'))
            ->when($section !== 'note', fn ($q) => $q->where('section', $section))
            // Lane locked-assistant (W-0608): a locked note is left out while the locked area is closed.
            ->tap(fn ($q) => $this->unlocked($q, 'note'))
            ->orderByDesc('pinned')->orderByDesc('updated_at')->limit(8)->get(['id', 'section', 'title', 'body']);
        if ($rows->isEmpty()) {
            return ['text' => $this->lockLine(__('You have no notes there.'), ['id' => 'note']), 'data' => ['notes' => []]];
        }

        return ['text' => $this->lockLine(__("Your latest notes:\n:list", ['list' => $rows->map(fn ($n) => '- '.Str::limit(($n->title ? $n->title.': ' : '').$n->body, 120))->implode("\n")]), ['id' => 'note'], $rows), 'data' => ['notes' => $rows->all()]];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function contacts(string $userId, string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['text' => __('Who should I look for? For example: find a contact Jane.'), 'data' => []];
        }
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($query)).'%';
        // Lane group-contacts (W-0682): the person's own contacts and the lists of the households and organizations
        // the person belongs to at this moment. A person outside a group reads none of its list.
        $rows = DB::table('crm_contacts')->where(fn ($w) => app(\App\Services\Contacts\GroupContacts::class)->orGroups($w->where('user_id', $userId), $userId))->whereNull('deleted_at')
            ->where(fn ($w) => $w->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(organization) like ?', [$like])->orWhereRaw('lower(email) like ?', [$like]))
            // Lane locked-assistant (W-0608): a locked contact is left out while the locked area is closed.
            ->tap(fn ($q) => $this->unlocked($q, 'contact'))
            ->orderBy('name')->limit(8)->get(['id', 'name', 'organization', 'email', 'phone']);
        if ($rows->isEmpty()) {
            return ['text' => $this->lockLine(__('No contact matches ":query".', ['query' => $query]), ['id' => 'contact']), 'data' => ['contacts' => []]];
        }
        $this->lockLine('', ['id' => 'contact'], $rows);

        return ['text' => $rows->map(fn ($c) => '- '.$c->name.($c->organization ? ", {$c->organization}" : '').($c->email ? " <{$c->email}>" : '').($c->phone ? " {$c->phone}" : ''))->implode("\n"), 'data' => ['contacts' => $rows->all()]];
    }

    /**
     * Work row W-0867: one turn of a guide from the person's words. The model gives no guide token,
     * so a call starts a guide or answers that the words name none. A real act only shows its card.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    private function guide(string $userId, array $args): array
    {
        $user = \App\Models\User::find($userId);
        $words = trim((string) ($args['words'] ?? ''));
        $out = ($user !== null && $words !== '') ? app(\App\Services\Flows\Spoken\TypedGuides::class)->turn($user, $words) : null;
        if ($out === null) {
            return ['text' => __('Those words name no guide. Say for example: practice voting.'), 'data' => []];
        }

        return ['text' => (string) $out['text'], 'data' => array_filter([
            'flow' => $out['flow'] ?? null, 'step' => $out['step'] ?? null, 'open' => $out['open'] ?? null,
            'approval' => $out['approval'] ?? null,
        ], fn ($v) => $v !== null)];
    }
}
