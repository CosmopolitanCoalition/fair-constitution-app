<?php

namespace App\Services\Node;

use App\Support\NodeCatalog;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * W-0533 - the one class that answers "is this kit on" for this node.
 *
 * The saved node profile (NodeProfileService) is the store. This class reads it and maps a kit
 * to what it owns: page paths, menu entries and assistant tools. The route check, the menu and
 * the assistant all ask here.
 *
 * A node with no saved profile refuses nothing. The Individual kit is always on.
 */
class NodeKits
{
    /** The kits an operator can switch. Individual is never in this list. */
    public const SWITCHABLE = ['household', 'organization', 'community'];

    /**
     * Page paths each kit owns. A path matches when it is equal to an entry or sits under it.
     * The menu hides links to these paths and the route check refuses them when the kit is off.
     */
    public const PATHS = [
        'household' => ['/household'],
        'organization' => ['/organizations'],
        // Operator ruling 2026-12-12: the Community kit is about HOSTING a community on this box.
        // The pages that show communities stay open on every node, because a person reads
        // communities that other nodes host. So this kit owns no page path.
        'community' => [],
    ];

    /** Paths the setup wizard uses. They stay open until setup is complete. */
    private const SETUP_PATHS = ['/legislatures'];

    /**
     * Services a kit needs that run in their own container. The web process cannot start or
     * stop a container. It reports whether the keys are set and names the step for the operator.
     */
    private const SERVICES = [
        'community' => [
            ['id' => 'matrix', 'keys' => ['matrix.appservice.as_token', 'matrix.appservice.hs_token'], 'setup' => 'docker compose exec app php artisan matrix:setup', 'start' => 'docker compose --profile voice up -d matrix mas'],
            ['id' => 'livekit', 'keys' => ['matrix.livekit.api_key', 'matrix.livekit.api_secret'], 'setup' => 'docker compose exec app php artisan matrix:setup', 'start' => 'docker compose --profile voice up -d livekit'],
        ],
    ];

    /** How long one read of the profile is reused. A long-running worker sees a switch after this. */
    private const REUSE_SECONDS = 5.0;

    /** @var array{hosted: list<string>, saved: bool, setup_done: bool}|null */
    private ?array $state = null;

    private float $readAt = 0.0;

    public function __construct(private readonly NodeProfileService $profile) {}

    /**
     * The kits this node runs. `saved` is false when the node has no saved profile yet.
     *
     * @return array{hosted: list<string>, saved: bool, setup_done: bool}
     */
    public function state(): array
    {
        if ($this->state !== null && (microtime(true) - $this->readAt) < self::REUSE_SECONDS) {
            return $this->state;
        }
        $this->readAt = microtime(true);

        $row = null;
        try {
            $row = DB::table('instance_settings')->whereNull('deleted_at')->first();
        } catch (\Throwable) {
            // A box before its first database update has no settings table. Nothing is refused.
        }

        $setupDone = (bool) ($row->setup_completed_at ?? false);
        $raw = $row->hosted_node_types ?? null;
        $list = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

        if (is_array($list)) {
            return $this->state = ['hosted' => $this->profile->hosted($list), 'saved' => true, 'setup_done' => $setupDone];
        }

        // No saved profile: nothing is refused, so every kit counts as on. The node page shows the
        // same, and the first switch saves a list that changes only the kit the operator chose.
        return $this->state = ['hosted' => NodeProfileService::KITS, 'saved' => false, 'setup_done' => $setupDone];
    }

    /** Drops the remembered state, so the next read sees a change made in this request. */
    public function forget(): void
    {
        $this->state = null;
    }

    /** Is this kit on? Individual always is. A node with no saved profile runs every kit. */
    public function on(string $kit): bool
    {
        if ($kit === 'individual') {
            return true;
        }
        if (! in_array($kit, self::SWITCHABLE, true)) {
            return false;
        }
        $state = $this->state();

        return ! $state['saved'] || in_array($kit, $state['hosted'], true);
    }

    /** The kit that owns this path, or null when no switchable kit owns it. */
    public static function kitForPath(string $path): ?string
    {
        $path = '/'.trim($path, '/');
        foreach (self::PATHS as $kit => $prefixes) {
            foreach ($prefixes as $prefix) {
                if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                    return $kit;
                }
            }
        }

        return null;
    }

    /** The kit that refuses this path right now, or null when the path is open. */
    public function blocks(string $path): ?string
    {
        $kit = self::kitForPath($path);
        if ($kit === null || $this->on($kit)) {
            return null;
        }
        if (! $this->state()['setup_done']) {
            $path = '/'.trim($path, '/');
            foreach (self::SETUP_PATHS as $prefix) {
                if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                    return null;
                }
            }
        }

        return $kit;
    }

    /** What every page receives: the kits that are on, and the paths the menu must hide. */
    public function shared(): array
    {
        $on = ['individual'];
        $off = [];
        foreach (self::SWITCHABLE as $kit) {
            if ($this->on($kit)) {
                $on[] = $kit;
            } else {
                $off = array_merge($off, self::PATHS[$kit]);
            }
        }

        return ['on' => $on, 'off_paths' => $off];
    }

    /** The kit an assistant tool belongs to: the kit that owns the tool's datastore. */
    public static function kitForTool(string $toolId): string
    {
        $storeId = null;
        foreach (NodeCatalog::assistantTools() as $tool) {
            if ($tool['id'] === $toolId) {
                $storeId = $tool['store'] ?? null;
                break;
            }
        }

        return $storeId === null ? 'individual' : self::kitForStore($storeId);
    }

    /** The kit a datastore belongs to: its owner in the catalog. */
    public static function kitForStore(string $storeId): string
    {
        foreach (NodeCatalog::datastores() as $store) {
            if ($store['id'] === $storeId) {
                return in_array($store['owner'], self::SWITCHABLE, true) ? $store['owner'] : 'individual';
            }
        }

        return 'individual';
    }

    public function toolOn(string $toolId): bool
    {
        return $this->on(self::kitForTool($toolId));
    }

    public function storeOn(string $storeId): bool
    {
        return $this->on(self::kitForStore($storeId));
    }

    /**
     * Switches one kit on or off and saves the node profile. The scope text of every kit that
     * stays on is kept. The profile store holds scope text only for a kit that is on.
     *
     * @return list<array<string, mixed>> the rows for the node page after the change
     */
    public function set(string $kit, bool $on, ?string $actorId = null): array
    {
        if (! in_array($kit, self::SWITCHABLE, true)) {
            throw new InvalidArgumentException($kit === 'individual' ? __('The Individual kit is always on.') : __('Unknown node kit: :kit', ['kit' => $kit]));
        }

        $this->forget();
        $hosted = $this->state()['hosted'];
        $hosted = $on ? array_merge($hosted, [$kit]) : array_values(array_diff($hosted, [$kit]));
        $this->profile->save($hosted, $this->profile->read()['scopes'], $actorId);
        $this->forget();

        return $this->rows();
    }

    /**
     * The four kits for the node page: is each one on, can it be switched, and which container
     * services it needs.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        $hosted = $this->state()['hosted'];
        $notes = [
            'individual' => [__('Individual'), __('Always on. Every person starts in a household of one.')],
            'household' => [__('Household'), __('An organization type with presets and succession triggers.')],
            'organization' => [__('Organization'), __('Members, boards, departments, ledgers.')],
            'community' => [__('Community'), __('The simulation or a real community, with the civic engine.')],
        ];
        $rows = [];
        foreach (NodeProfileService::KITS as $kit) {
            $rows[] = [
                'id' => $kit,
                'label' => $notes[$kit][0],
                'on' => $kit === 'individual' || in_array($kit, $hosted, true),
                'locked' => $kit === 'individual',
                'note' => $notes[$kit][1],
                'services' => $this->services($kit),
            ];
        }

        // Lane light-install (W-0722): on a light install the community part is dormant. Its row
        // says so and links the page that tells how to wake it on a bigger computer.
        foreach ($rows as $i => $row) {
            $rows[$i]['dormant'] = $row['id'] === 'community' && \App\Support\LightInstall::active();
            if ($rows[$i]['dormant']) {
                // Lane satellite-node: a satellite node says why with its own sentence.
                $rows[$i]['note'] = \App\Support\LightInstall::sentence();
                $rows[$i]['wake_href'] = '/node/community-dormant';
                // The light stack has no chat or voice container, so their start steps do not apply here.
                $rows[$i]['services'] = [];
            }
        }

        return $rows;
    }

    /**
     * The container services of a kit. `ready` says the keys are set in the node's settings.
     * It does not say the container is running: this process cannot see that.
     *
     * @return list<array{id: string, ready: bool, step: string}>
     */
    public function services(string $kit): array
    {
        $out = [];
        foreach (self::SERVICES[$kit] ?? [] as $service) {
            $ready = true;
            foreach ($service['keys'] as $key) {
                if (trim((string) config($key)) === '') {
                    $ready = false;
                }
            }
            $out[] = ['id' => $service['id'], 'ready' => $ready, 'step' => $ready ? $service['start'] : $service['setup']];
        }

        return $out;
    }
}
