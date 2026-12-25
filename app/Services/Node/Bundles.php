<?php

namespace App\Services\Node;

use App\Services\Assistant\ToolCatalog;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\OAuthAccounts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0526 - the one owner of bundles. A bundle is a named set of assistant toolkits, pages and
 * outside connections, for example "Mail and calendar". This class answers "is this bundle
 * installed for this person", installs and removes a bundle, and checks what works.
 *
 * Two owners choose. The node comes first, then the person:
 *
 *   the node     the operator adds a bundle for everyone, or blocks it for everyone
 *   a person     the person adds or removes a bundle for themselves
 *
 * Installing switches the bundle's toolkits on through the tool catalog (ToolCatalog). Removing
 * switches them off. No data is deleted by a removal. The tool catalog stays the owner of the
 * tool switches: this class never writes a switch itself.
 *
 * A connection is made by the person on the connected services pages. This class only reads
 * whether it is made and asks the service whether it answers. It never starts or stops a
 * container: the web process has no control over the programs on the box.
 */
class Bundles
{
    /** The owner name of the node's own rows in node_bundles. */
    public const NODE = 'node';

    /** The connected services that have a guided setup page (ServicesController::setup). */
    public const GUIDED = ['home_assistant', 'zabbix', 'cloudflare'];

    /**
     * Every bundle. "kit" is the node kit the bundle needs. "toolkits" are ids in ToolCatalog::TOOLKITS;
     * a toolkit belongs to one bundle at most. "pages" are the pages the bundle shows. "connections"
     * are groups of connected services: one made service of a group is enough for the group.
     * "keeps" says what stays on the node when the bundle is removed.
     */
    public const CATALOG = [
        'mail_calendar' => [
            'name' => 'Mail and calendar',
            'note' => 'Your calendar, your contacts and your inbox, and the assistant tools that read them.',
            'kit' => 'individual',
            'toolkits' => ['calendar', 'mail', 'people'],
            'pages' => [
                ['href' => '/workspace/calendar', 'name' => 'Calendar'],
                ['href' => '/workspace/inbox', 'name' => 'Inbox'],
                ['href' => '/workspace/contacts', 'name' => 'Contacts'],
            ],
            'connections' => [
                ['id' => 'account', 'name' => 'A mail and calendar account', 'providers' => ['microsoft', 'google'], 'required' => true,
                    'why' => 'Without an account, the calendar and inbox hold only what you type here.'],
            ],
            'keeps' => 'Your events, contacts and copied mail stay on this box. So does the account connection.',
        ],
        'tasks_notes' => [
            'name' => 'Tasks and notes',
            'note' => 'Your task list and your notes, and the assistant tools that read and add to them.',
            'kit' => 'individual',
            'toolkits' => ['tasks', 'notes'],
            'pages' => [
                ['href' => '/workspace/tasks', 'name' => 'Tasks'],
                ['href' => '/workspace/notes', 'name' => 'Notes'],
            ],
            'connections' => [],
            'keeps' => 'Your tasks and notes stay on this box.',
        ],
        'home_media' => [
            'name' => 'Home media',
            'note' => 'Music and video from a folder on this box, played on your screens and speakers.',
            'kit' => 'individual',
            'toolkits' => ['media'],
            'pages' => [
                ['href' => '/workspace/media', 'name' => 'Media'],
                ['href' => '/workspace/devices', 'name' => 'Devices'],
            ],
            'connections' => [
                ['id' => 'library', 'name' => 'A media folder', 'providers' => ['media'], 'required' => true,
                    'why' => 'The media page needs a folder on this box to browse.'],
                ['id' => 'player', 'name' => 'A screen or speaker', 'providers' => ['home_assistant', 'lg_webos', 'kodi', 'roku', 'sonos', 'denon', 'musiccast', 'upnp_renderer'], 'required' => false,
                    'why' => 'With a screen or speaker connected, media plays in a room.'],
            ],
            'keeps' => 'Your media files are never touched. The folder setting and the device connections stay.',
        ],
        'streaming' => [
            'name' => 'Streaming',
            'note' => 'Send a live room out to a streaming service, and keep your own list of broadcasts.',
            'kit' => 'individual',
            'toolkits' => [],
            'pages' => [
                ['href' => '/rooms', 'name' => 'Live rooms'],
                ['href' => '/broadcasts/send', 'name' => 'My broadcasts, and a stream from another tool'],
                ['href' => '/broadcasts/rooms', 'name' => 'Broadcast a room on another box'],
            ],
            'connections' => [
                ['id' => 'target', 'name' => 'A place to stream to', 'providers' => ['youtube_key', 'twitch_key', 'facebook_key', 'rtmp', 'restream'], 'required' => true,
                    'why' => 'A broadcast needs the stream key of one service.'],
            ],
            'keeps' => 'Your past broadcasts and your stream keys stay.',
        ],
        'voice' => [
            'name' => 'Voice',
            'note' => 'Speak to the assistant and hear a summary of your day.',
            'kit' => 'individual',
            'toolkits' => ['daily'],
            'pages' => [
                ['href' => '/workspace/voice', 'name' => 'Voice'],
                ['href' => '/workspace/jarvis', 'name' => 'Assistant'],
            ],
            'connections' => [
                ['id' => 'model', 'name' => 'A language model', 'providers' => ['model', 'local_model'], 'required' => false,
                    'why' => 'With a model connected, the assistant answers open questions. Without one it knows only its fixed commands.'],
            ],
            'keeps' => 'Your conversations and the model connection stay.',
        ],
        'phone_texts' => [
            'name' => 'Phone and texts',
            'note' => 'Calls and text messages on your own lines.',
            'kit' => 'individual',
            'toolkits' => ['phone'],
            'pages' => [
                ['href' => '/workspace/texts', 'name' => 'Texts'],
                ['href' => '/workspace/phone', 'name' => 'Phone'],
            ],
            'connections' => [
                ['id' => 'texts', 'name' => 'A text message line', 'providers' => ['texts'], 'required' => true,
                    'why' => 'Texts are read and sent through your own line.'],
                ['id' => 'phone', 'name' => 'A softphone service', 'providers' => ['phone'], 'required' => false,
                    'why' => 'Calls from this box need a softphone service that you run.'],
            ],
            'keeps' => 'Your line settings stay. Messages stay with your provider.',
        ],
        'node_care' => [
            'name' => 'Box care',
            'note' => 'The health of this box, and the outside services that watch and reach it.',
            'kit' => 'individual',
            // Lane network-voice (W-0738): the network tools of the assistant come with node care.
            'toolkits' => ['node', 'network'],
            'pages' => [
                ['href' => '/node/health', 'name' => 'Box health'],
                // Lane monitoring (W-0724, W-0739): Zabbix problems and UniFi devices of the owner's own services.
                ['href' => '/machines', 'name' => 'Machines and network'],
            ],
            'connections' => [
                ['id' => 'monitoring', 'name' => 'Monitoring', 'providers' => ['zabbix', 'unifi', 'snmp'], 'required' => false,
                    'why' => 'Monitoring watches your other machines.'],
                ['id' => 'reach', 'name' => 'A domain and tunnel', 'providers' => ['cloudflare'], 'required' => false,
                    'why' => 'A tunnel makes this box reachable from outside your home.'],
            ],
            'keeps' => 'The health history and the service connections stay.',
        ],
        'organizations' => [
            'name' => 'Organizations',
            'note' => 'The organizations you belong to, and the assistant tool that lists them.',
            'kit' => 'organization',
            'toolkits' => ['organizations'],
            'pages' => [
                ['href' => '/organizations', 'name' => 'Organizations'],
            ],
            'connections' => [],
            'keeps' => 'Your memberships and the records of each organization stay.',
        ],
        // Lane node-mail (W-0501): the node's own mail server on its domain. Its program is "mail_server" in BundlePrograms.
        'node_mail' => [
            'name' => 'Mail server',
            'note' => 'Mail on the domain of this box: people here get mail at their own address, and send it after they approve it.',
            'kit' => 'individual',
            'toolkits' => [],
            'pages' => [
                ['href' => '/settings/mail', 'name' => 'Mail on this box'],
                ['href' => '/workspace/inbox', 'name' => 'Inbox'],
            ],
            'connections' => [],
            'keeps' => 'The mail people received stays in their inbox. The signing keys stay with the domains.',
        ],
        // Lane home-shares (W-0729): the home file share. Each person makes a share password on the folders page.
        'folders' => [
            'name' => 'Home folders',
            'note' => 'Your own folder and your household folder, opened from the computers and phones of your home.',
            'kit' => 'individual',
            'toolkits' => [],
            'pages' => [
                ['href' => '/settings/folders', 'name' => 'Home folders'],
            ],
            'connections' => [],
            'keeps' => 'Your files stay on this box. Share passwords stay until you revoke them.',
        ],
        // Row W-1115: signatures on documents with DocuSeal. Its program is "signing" in BundlePrograms.
        'signing' => [
            'name' => 'Signing',
            'note' => 'Sign an agreement on a phone and keep the signed PDF with its audit trail.',
            'kit' => 'individual',
            'toolkits' => [],
            'pages' => [
                ['href' => '/node/signing', 'name' => 'Signing program'],
            ],
            'connections' => [
                ['id' => 'signing', 'name' => 'DocuSeal', 'providers' => ['docuseal'], 'required' => false,
                    'why' => 'DocuSeal shows a document on a phone and takes the signature.'],
            ],
            'keeps' => 'The signed files and the signing program keep their data. Signing inside this app works without it.',
        ],
    ];

    /** Whether the bundle table exists. Read once for each instance. */
    private ?bool $hasTable = null;

    /** Whether the connected services table exists. Read once for each instance. */
    private ?bool $hasServices = null;

    public function __construct(
        private readonly ToolCatalog $tools,
        private readonly NodeKits $kits,
        private readonly Integrations $integrations,
    ) {}

    /** @return array<string, mixed>|null one bundle with its id, or null when it does not exist */
    public static function find(string $bundleId): ?array
    {
        return isset(self::CATALOG[$bundleId]) ? ['id' => $bundleId] + \App\Support\Words::of(self::CATALOG[$bundleId], ['name', 'note', 'why', 'keeps']) : null;
    }

    /**
     * Is this bundle installed for this person right now? This is the one answer every caller reads.
     * The node comes first: a kit that is off or a block by the operator beats a person's install.
     * Then the person's own choice. With no choice by the person, the node's install counts.
     */
    public function installed(string $userId, string $bundleId): bool
    {
        $bundle = self::find($bundleId);
        if ($bundle === null) {
            return false;
        }

        return $this->answer($bundle, $this->states(self::NODE)[$bundleId] ?? null, $this->states($userId)[$bundleId] ?? null)['installed'];
    }

    /**
     * The same answer with its reason. "by" is one of: kit, node, person, nobody. It is null when
     * the bundle is installed.
     *
     * @param  array<string, mixed>  $bundle
     * @return array{installed: bool, by: ?string}
     */
    private function answer(array $bundle, ?string $nodeState, ?string $mineState): array
    {
        if (! $this->kits->on((string) $bundle['kit'])) {
            return ['installed' => false, 'by' => 'kit'];
        }
        if ($nodeState === 'blocked') {
            return ['installed' => false, 'by' => 'node'];
        }
        if ($mineState === 'installed') {
            return ['installed' => true, 'by' => null];
        }
        if ($mineState === 'removed') {
            return ['installed' => false, 'by' => 'person'];
        }

        return $nodeState === 'installed' ? ['installed' => true, 'by' => null] : ['installed' => false, 'by' => 'nobody'];
    }

    /**
     * A person adds a bundle for themselves. The bundle's toolkits and tools are switched on for
     * the person through the tool catalog. Returns a sentence when it cannot be done, else null.
     */
    public function install(string $userId, string $bundleId): ?string
    {
        $bundle = self::find($bundleId);
        if ($bundle === null) {
            return __('That bundle does not exist.');
        }
        if (! $this->tableExists()) {
            return __('This box needs a database update before that can be saved.');
        }
        if (! $this->kits->on((string) $bundle['kit'])) {
            return self::kitSentence((string) $bundle['kit']);
        }
        if (($this->states(self::NODE)[$bundleId] ?? null) === 'blocked') {
            return __('This box does not allow this bundle.');
        }

        // Only a switch the person set to off is changed. A tool the node forbids stays off, and the check says so.
        $listing = $this->tools->listing($userId);
        foreach ($listing['toolkits'] as $toolkit) {
            if (in_array($toolkit['id'], $bundle['toolkits'], true) && $toolkit['mine_off']) {
                $this->tools->setPerson($userId, 'toolkit', (string) $toolkit['id'], true);
            }
        }
        foreach ($listing['tools'] as $tool) {
            if (in_array($tool['toolkit'], $bundle['toolkits'], true) && $tool['mine_off']) {
                $this->tools->setPerson($userId, 'tool', (string) $tool['id'], true);
            }
        }
        $this->write($userId, 'person', $bundleId, 'installed', $userId);

        return null;
    }

    /**
     * A person removes a bundle for themselves. The bundle's toolkits are switched off for the
     * person. Nothing is deleted: the data and the connections stay. Returns a sentence when it
     * cannot be done, else null.
     */
    public function remove(string $userId, string $bundleId): ?string
    {
        $bundle = self::find($bundleId);
        if ($bundle === null) {
            return __('That bundle does not exist.');
        }
        if (! $this->tableExists()) {
            return __('This box needs a database update before that can be saved.');
        }
        foreach ($bundle['toolkits'] as $toolkit) {
            $this->tools->setPerson($userId, 'toolkit', (string) $toolkit, false);
        }
        $this->write($userId, 'person', $bundleId, 'removed', $userId);

        return null;
    }

    /**
     * The node operator chooses for the whole node. The caller checks that the person is the operator.
     * "installed" adds the bundle for everyone who did not remove it. "blocked" forbids its toolkits
     * for everyone. "open" leaves the choice to each person. Returns a sentence when it cannot be done.
     */
    public function setNode(string $bundleId, string $state, string $byUserId): ?string
    {
        $bundle = self::find($bundleId);
        if ($bundle === null) {
            return __('That bundle does not exist.');
        }
        if (! in_array($state, ['installed', 'blocked', 'open'], true)) {
            return __('That choice does not exist.');
        }
        if (! $this->tableExists()) {
            return __('This box needs a database update before that can be saved.');
        }
        $before = $this->states(self::NODE)[$bundleId] ?? null;
        // A block switches the toolkits off for the node. An install lifts the node's limit on them.
        // Opening lifts the limit only when this bundle's block set it.
        if ($state === 'blocked' || $state === 'installed' || $before === 'blocked') {
            foreach ($bundle['toolkits'] as $toolkit) {
                $problem = $this->tools->setNode('toolkit', (string) $toolkit, $state !== 'blocked', $byUserId);
                if ($problem !== null) {
                    return $problem;
                }
            }
        }
        $this->write(self::NODE, 'node', $bundleId, $state === 'open' ? null : $state, $byUserId);

        return null;
    }

    /**
     * Setup flow S7.1 (W-0781): the features panel. One tile per bundle with the choice of the
     * node, and the memory and disk of the programs it runs on this box, read from measurement
     * (BundlePrograms::figures; an estimate only while a program was never measured, marked so).
     * A tile is "short" when the memory its programs need is more than the host has free now.
     * Every tool is already on the box: the panel only says which tools are active.
     *
     * @param  array{memory_mb: ?int, memory_free_mb: ?int, disk_free_gb: ?int}|null  $host  the host figures; null reads them
     * @return array{host: array<string, ?int>, tiles: list<array<string, mixed>>}
     */
    public function features(?array $host = null): array
    {
        $host ??= self::hostSize();
        $node = $this->states(self::NODE);
        $programs = app(BundlePrograms::class);
        $tiles = [];
        foreach (self::CATALOG as $id => $bundle) {
            $memory = 0;
            $disk = null;
            $kind = 'none';
            foreach (BundlePrograms::forBundle($id) as $programId) {
                $f = $programs->figures($programId);
                $memory += (int) ($f['memory_bytes'] ?? 0);
                $kind = $kind === 'estimate' || $f['memory_kind'] === 'estimate' ? 'estimate' : 'measured';
                if ($f['disk_bytes'] !== null) {
                    $disk = (int) $disk + (int) $f['disk_bytes'];
                }
            }
            $free = $host['memory_free_mb'] ?? null;
            $tiles[] = [
                'id' => $id, 'name' => \App\Support\Words::of($bundle['name']), 'note' => __($bundle['note']), 'kit' => $bundle['kit'],
                'node' => $node[$id] ?? 'open', 'on' => ($node[$id] ?? null) === 'installed',
                'programs' => BundlePrograms::forBundle($id),
                'memory_bytes' => $kind === 'none' ? null : $memory, 'memory_kind' => $kind, 'disk_bytes' => $disk,
                'short' => $kind !== 'none' && $free !== null && $memory > $free * 1048576,
            ];
        }

        return ['host' => $host, 'tiles' => $tiles];
    }

    /** The tiles the owner chose become installed for the node. A tile that was installed and is not chosen goes back to open. */
    public function chooseFeatures(array $chosen, string $byUserId): ?string
    {
        $node = $this->states(self::NODE);
        foreach (array_keys(self::CATALOG) as $id) {
            $want = in_array($id, $chosen, true);
            if ($want && ($node[$id] ?? null) !== 'installed') {
                $problem = $this->setNode($id, 'installed', $byUserId);
            } elseif (! $want && ($node[$id] ?? null) === 'installed') {
                $problem = $this->setNode($id, 'open', $byUserId);
            } else {
                $problem = null;
            }
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /**
     * The host figures: total and free memory from /proc/meminfo (the host, not this container),
     * and the free disk of the application folder. Null where the box cannot tell.
     *
     * @return array{memory_mb: ?int, memory_free_mb: ?int, disk_free_gb: ?int}
     */
    public static function hostSize(): array
    {
        $total = null;
        $free = null;
        $info = is_readable('/proc/meminfo') ? (string) @file_get_contents('/proc/meminfo') : '';
        if (preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $info, $m)) {
            $total = (int) round(((int) $m[1]) / 1024);
        }
        if (preg_match('/^MemAvailable:\s+(\d+)\s+kB/m', $info, $m)) {
            $free = (int) round(((int) $m[1]) / 1024);
        }
        $disk = @disk_free_space(base_path());

        return ['memory_mb' => $total, 'memory_free_mb' => $free, 'disk_free_gb' => $disk ? (int) round($disk / 1073741824) : null];
    }

    /**
     * What the bundles page shows one person: every bundle, who chose what, its tools with the
     * state of each, its pages, and its connections with whether each is made.
     *
     * @return list<array<string, mixed>>
     */
    public function listing(string $userId): array
    {
        $node = $this->states(self::NODE);
        $mine = $this->states($userId);
        $tools = $this->toolStates($userId);
        $services = $this->services($userId);
        $out = [];
        foreach (array_keys(self::CATALOG) as $id) {
            $bundle = self::find($id);
            $answer = $this->answer($bundle, $node[$id] ?? null, $mine[$id] ?? null);
            $out[] = [
                'id' => $id, 'name' => $bundle['name'], 'note' => $bundle['note'], 'keeps' => $bundle['keeps'],
                'kit' => $bundle['kit'], 'kit_on' => $this->kits->on((string) $bundle['kit']),
                'node' => $node[$id] ?? 'open', 'mine' => $mine[$id] ?? 'none',
                'installed' => $answer['installed'], 'by' => $answer['by'],
                'tools' => array_values(array_filter($tools, fn ($t) => in_array($t['toolkit'], $bundle['toolkits'], true))),
                // The pages are shown as links when the bundle is installed.
                'pages' => $bundle['pages'],
                'connections' => array_map(fn ($group) => $this->groupView($group, $services), $bundle['connections']),
            ];
        }

        return $out;
    }

    /**
     * The check: for each bundle, what works and what is missing, in plain sentences.
     * A missing item is a kit that is off, a block by the node, a tool that is switched off,
     * a connection that is not made, or a service that does not answer.
     * With $live set, each made connection of an installed bundle is asked now. Otherwise the
     * result of its last test is read.
     *
     * @return list<array{id: string, name: string, installed: bool, ok: bool, works: list<string>, missing: list<array<string, mixed>>, notes: list<array<string, mixed>>}>
     */
    public function check(string $userId, ?string $bundleId = null, bool $live = true): array
    {
        $node = $this->states(self::NODE);
        $mine = $this->states($userId);
        $tools = $this->toolStates($userId);
        $services = $this->services($userId);
        $asked = [];
        $out = [];
        foreach (array_keys(self::CATALOG) as $id) {
            if ($bundleId !== null && $bundleId !== $id) {
                continue;
            }
            $bundle = self::find($id);
            $answer = $this->answer($bundle, $node[$id] ?? null, $mine[$id] ?? null);
            $works = [];
            $missing = [];
            $notes = [];

            if ($answer['by'] === 'kit') {
                $missing[] = self::item('kit', self::kitSentence((string) $bundle['kit']), [['name' => __('This box'), 'href' => '/node']]);
            } elseif ($answer['by'] === 'node') {
                $missing[] = self::item('node', __('This box does not allow this bundle. The box operator can change that.'));
            } elseif (! $answer['installed']) {
                $missing[] = self::item('not-added', $answer['by'] === 'person' ? __('You removed this bundle. Add it again to use it.') : __('You have not added this bundle yet.'));
            } else {
                $works[] = __('The bundle is added.');
            }

            foreach ($tools as $tool) {
                if (! in_array($tool['toolkit'], $bundle['toolkits'], true)) {
                    continue;
                }
                if ($tool['on']) {
                    $works[] = __(':name works.', ['name' => $tool['name']]);
                } elseif ($tool['by'] === 'not-built') {
                    $notes[] = self::item('not-built', __(':name is not built yet. Nothing is wrong on your side.', ['name' => $tool['name']]));
                } elseif ($tool['by'] === 'kit') {
                    // The kit sentence above already says it once for the whole bundle.
                    continue;
                } elseif ($tool['by'] === 'node') {
                    $missing[] = self::item('tool', __('This box does not allow the tool :name.', ['name' => $tool['name']]));
                } else {
                    $missing[] = self::item('tool', __('You switched the tool :name off.', ['name' => $tool['name']]), [['name' => __('Assistant tools'), 'href' => '/settings/tools']]);
                }
            }

            foreach ($bundle['connections'] as $group) {
                $made = array_values(array_filter($services, fn ($s) => $s['made'] && in_array($s['base'], $group['providers'], true)));
                if ($made === []) {
                    $text = __(':name is not connected.', ['name' => $group['name']]).' '.$group['why'];
                    if ($group['required']) {
                        $missing[] = self::item('connection', $text, $this->links($group));
                    } else {
                        $notes[] = self::item('connection', $text, $this->links($group));
                    }

                    continue;
                }
                foreach ($made as $service) {
                    // One service is asked once for each check. A last result that was only read is kept
                    // apart, so a bundle that is not added never hides the live answer for an added one.
                    $now = $live && $answer['installed'];
                    $slot = $service['key'].($now ? '|live' : '|last');
                    $asked[$slot] ??= $this->ask($userId, $service, $now);
                    $result = $asked[$slot];
                    if ($result['ok'] === false) {
                        $missing[] = self::item('service', __(':name does not answer.', ['name' => $service['name']]).' '.$result['message'], [['name' => __('Connected services'), 'href' => '/connections/services']]);
                    } elseif ($result['ok'] === true) {
                        $works[] = __(':name answers.', ['name' => $service['name']]);
                    } else {
                        $works[] = __(':name is connected. It was not tested yet.', ['name' => $service['name']]);
                    }
                }
            }

            $out[] = ['id' => $id, 'name' => $bundle['name'], 'installed' => $answer['installed'], 'ok' => $missing === [],
                'works' => $works, 'missing' => $missing, 'notes' => $notes];
        }

        return $out;
    }

    /**
     * Does one connected service answer? With $live it is asked now and the result is kept on its
     * row, as the test button on the services page does. Without $live the last result is read.
     * A television that shows a prompt on its screen is never asked here: that test waits for the person.
     *
     * @param  array<string, mixed>  $service
     * @return array{ok: ?bool, message: string}  ok is null when the service was never tested
     */
    private function ask(string $userId, array $service, bool $live): array
    {
        if ($live && ! $service['prompts']) {
            try {
                $result = $this->integrations->ping($userId, (string) $service['key']);
            } catch (\Throwable) {
                $result = ['ok' => false, 'message' => __('The service did not answer.')];
            }
            DB::table('user_integrations')->where(['user_id' => $userId, 'provider' => $service['key']])->update([
                'last_status' => $result['ok'] ? 'ok' : 'failed', 'last_message' => mb_substr((string) $result['message'], 0, 200), 'last_checked_at' => now(),
            ]);

            return ['ok' => (bool) $result['ok'], 'message' => (string) $result['message']];
        }
        if ($service['last_status'] === null) {
            return ['ok' => null, 'message' => ''];
        }

        return ['ok' => $service['last_status'] === 'ok', 'message' => (string) ($service['last_message'] ?? '')];
    }

    /**
     * The person's connected services that are switched on. "made" is true when the required
     * settings are filled in and, for an account sign-in, the account is connected.
     * A person has at most a few dozen of these rows.
     *
     * @return list<array<string, mixed>>
     */
    private function services(string $userId): array
    {
        $this->hasServices ??= Schema::hasTable('user_integrations');
        if (! $this->hasServices) {
            return [];
        }
        $out = [];
        $rows = DB::table('user_integrations')->where('user_id', $userId)->where('enabled', true)->orderBy('created_at')
            ->get(['provider', 'config', 'last_status', 'last_message']);
        foreach ($rows as $row) {
            $key = (string) $row->provider;
            $provider = Integrations::provider($key);
            if ($provider === null) {
                continue;
            }
            $config = json_decode((string) $row->config, true) ?: [];
            $made = true;
            foreach ($provider['fields'] ?? [] as $field) {
                if (! empty($field['required']) && trim((string) ($config[$field['key']] ?? '')) === '') {
                    $made = false;
                }
            }
            if ($made && isset($provider['oauth'])) {
                $made = app(OAuthAccounts::class)->connected($config);
            }
            $label = trim((string) ($config['_label'] ?? ''));
            $out[] = [
                'key' => $key, 'base' => Integrations::base($key),
                'name' => $label !== '' && $label !== $key ? $provider['name'].' ('.$label.')' : (string) $provider['name'],
                'made' => $made, 'prompts' => ($provider['protocol'] ?? '') === 'ssap',
                'last_status' => $row->last_status, 'last_message' => $row->last_message,
            ];
        }

        return $out;
    }

    /**
     * One connection group for the page: is it made, and where each of its services is set up.
     *
     * @param  array<string, mixed>  $group
     * @param  list<array<string, mixed>>  $services
     * @return array<string, mixed>
     */
    private function groupView(array $group, array $services): array
    {
        $madeBases = [];
        foreach ($services as $service) {
            if ($service['made']) {
                $madeBases[$service['base']] = true;
            }
        }
        $providers = [];
        foreach ($this->links($group) as $link) {
            $providers[] = $link + ['made' => isset($madeBases[$link['id']])];
        }

        return ['id' => $group['id'], 'name' => $group['name'], 'why' => $group['why'], 'required' => (bool) $group['required'],
            'made' => array_intersect($group['providers'], array_keys($madeBases)) !== [], 'providers' => $providers];
    }

    /**
     * Where a person sets up each service of a connection group: the guided setup when the
     * service has one, else the connected services page.
     *
     * @param  array<string, mixed>  $group
     * @return list<array{id: string, name: string, href: string}>
     */
    private function links(array $group): array
    {
        $out = [];
        foreach ($group['providers'] as $id) {
            $provider = Integrations::provider((string) $id);
            if ($provider === null) {
                // A connector file that is not on this node is left out.
                continue;
            }
            // Lane setup-recipes (W-0561): a service with a guided setup links to it.
            $guided = in_array($id, self::GUIDED, true) || \App\Services\Integrations\SetupRecipes::service((string) $id) !== null;
            $out[] = ['id' => (string) $id, 'name' => (string) $provider['name'],
                'href' => $guided ? '/connections/services/'.$id.'/setup' : '/connections/services'];
        }

        return $out;
    }

    /**
     * Every tool with whether it runs for this person now and, if not, who switched it off:
     * not-built, kit, node or person. The tool catalog gives the facts.
     *
     * @return list<array{id: string, name: string, toolkit: string, on: bool, by: ?string}>
     */
    private function toolStates(string $userId): array
    {
        $listing = $this->tools->listing($userId);
        $nodeOff = [];
        foreach ($listing['toolkits'] as $toolkit) {
            $nodeOff[$toolkit['id']] = (bool) $toolkit['node_off'];
        }
        $out = [];
        foreach ($listing['tools'] as $tool) {
            $by = null;
            if (! $tool['on']) {
                $by = match (true) {
                    $tool['status'] === 'not_built' => 'not-built',
                    ! $tool['kit_on'] => 'kit',
                    $tool['node_off'] || ! empty($nodeOff[$tool['toolkit']]) => 'node',
                    default => 'person',
                };
            }
            $out[] = ['id' => (string) $tool['id'], 'name' => (string) $tool['name'], 'toolkit' => (string) $tool['toolkit'], 'on' => (bool) $tool['on'], 'by' => $by];
        }

        return $out;
    }

    /**
     * One line of a check.
     *
     * @param  list<array<string, string>>  $links
     * @return array{kind: string, text: string, links: list<array<string, string>>}
     */
    private static function item(string $kind, string $text, array $links = []): array
    {
        return ['kind' => $kind, 'text' => $text, 'links' => $links];
    }

    /** The sentence for a bundle whose node kit is off. */
    private static function kitSentence(string $kit): string
    {
        return __('The :kit part of this box is switched off. The box operator switches it on under This box.', ['kit' => __(ucfirst($kit))]);
    }

    /**
     * The bundle choices of one owner: bundle id to state.
     *
     * @return array<string, string>
     */
    private function states(string $owner): array
    {
        if (! $this->tableExists()) {
            return [];
        }
        $out = [];
        foreach (DB::table('node_bundles')->where('owner', $owner)->get(['bundle', 'state']) as $row) {
            $out[(string) $row->bundle] = (string) $row->state;
        }

        return $out;
    }

    /** Saves the choice of one owner for one bundle. A null state removes the choice. */
    private function write(string $owner, string $ownerKind, string $bundleId, ?string $state, string $byUserId): void
    {
        DB::table('node_bundles')->where(['owner' => $owner, 'bundle' => $bundleId])->delete();
        if ($state !== null) {
            DB::table('node_bundles')->insert([
                'id' => (string) Str::uuid(), 'owner' => $owner, 'owner_kind' => $ownerKind, 'bundle' => $bundleId, 'state' => $state,
                'set_by' => $byUserId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** A node before its database update has no bundle table. Nothing is installed there. */
    private function tableExists(): bool
    {
        return $this->hasTable ??= Schema::hasTable('node_bundles');
    }
}
