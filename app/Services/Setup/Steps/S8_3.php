<?php

namespace App\Services\Setup\Steps;

use App\Models\InstanceCapability;
use App\Models\User;
use App\Services\Federation\CapabilityService;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\MeshGateService;
use App\Services\Identity\MeshRoleGrantService;
use App\Support\DisplaySession;
use App\Support\FoundingContext;
use App\Support\ReaderLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Setup flow S8.3 (W-0788): the founding roles and channels. Host step, deeper branch. The role
 * card and the channels moved here from /setup/operator.
 *
 * A role card for the owner, and the capability channels, each with a switch, what it lets the
 * box do and whether it still needs setting up (a secure address, chat and calls). 'All' turns on
 * every channel. Skip keeps the owner as operator with no extra role.
 *
 * The save follows the same service path as SetupController::establishFoundingRoles
 * (POST /api/setup/operator/roles/establish): a governed channel goes through
 * MeshRoleGrantService::selfGrantFounding, a self-asserted one through
 * CapabilityService::registerSelf.
 *
 * A governed channel self-grants only while FoundingContext::isFounding() is true. That check
 * reads setup_completed_at, which the personal part sets (FirstRun::finish). So after the
 * personal part the page marks each governed channel 'locked' with a link to the operator
 * console, 'All' turns on only the channels that can turn on here, and a 'some' that names a
 * locked channel is refused. A channel that fails anyway is named in the error on the page;
 * the channels that turned on stay on.
 * The instance name comes from S1.3 and the self address from S5.1: nothing of the operator
 * profile is asked here.
 */
class S8_3 extends BaseStepPage
{
    public const MODES = ['all', 'some', 'skip'];

    public function component(): string
    {
        return S8_1::COMPONENT;
    }

    public function part(): string
    {
        return 'roles';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return DisplaySession::operator($request);
    }

    public function props(Request $request, array $ctx): array
    {
        $user = $request->user();

        return $this->shape((string) ($user?->display_name ?: $user?->name ?: ''), $this->channels($this->governedOpen()), $this->open());
    }

    public function sample(array $ctx): array
    {
        $channels = [];
        foreach (InstanceCapability::CHANNELS as $cap) {
            $governed = InstanceCapability::isGoverned($cap);
            $channels[] = [
                'capability' => $cap,
                'label' => \App\Support\Words::of((string) (config('mesh_channels.'.$cap.'.label') ?? $cap)),
                'what' => \App\Support\Words::of((string) (config('mesh_channels.'.$cap.'.what') ?? '')),
                'governed' => $governed,
                'established' => false,
                'needs_setup' => in_array($cap, ['broker.dns', 'broker.tls', 'matrix.homeserver', 'voice.sfu'], true),
                'locked' => false,
            ];
        }

        return $this->shape('Sam Rivera', $channels, true);
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'mode' => ['required', 'string', Rule::in(self::MODES)],
            'capabilities' => ['nullable', 'array', 'required_if:mode,some'],
            'capabilities.*' => ['string', Rule::in(InstanceCapability::CHANNELS)],
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        if ($data['mode'] === 'skip') {
            return ['next' => null, 'summary' => __('The owner stays operator'), 'reload' => false];
        }
        if (! $this->open()) {
            throw ValidationException::withMessages(['mode' => __('Roles are set here only before the community opens. Use the operator console.')]);
        }
        $governedOpen = $this->governedOpen();
        $already = $this->onAlready();
        $available = fn (string $cap) => $governedOpen || ! InstanceCapability::isGoverned($cap);
        if ($data['mode'] === 'all') {
            $wanted = array_values(array_filter(InstanceCapability::CHANNELS, $available));
        } else {
            // A channel that is on already needs nothing here.
            $wanted = array_values(array_diff(array_unique(array_map('strval', (array) ($data['capabilities'] ?? []))), $already));
            $locked = array_values(array_filter($wanted, fn (string $cap) => ! $available($cap)));
            if ($locked !== []) {
                throw ValidationException::withMessages(['capabilities' => __('These channels turn on only in the operator console now: :list', ['list' => $this->labels($locked)])]);
            }
        }

        app(InstanceIdentityService::class)->ensureIdentity();
        $turned = [];
        $failed = [];
        foreach ($wanted as $cap) {
            try {
                if (InstanceCapability::isGoverned($cap)) {
                    app(MeshRoleGrantService::class)->selfGrantFounding($cap);
                } else {
                    app(CapabilityService::class)->registerSelf($cap);
                }
                $turned[] = $cap;
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $cap;
            }
        }
        if ($failed !== []) {
            // The page shows this error. The channels that turned on stay on.
            throw ValidationException::withMessages(['capabilities' => $turned === []
                ? __('No channel could be turned on: :list', ['list' => $this->labels($failed)])
                : __('These channels did not turn on: :list. The others are on.', ['list' => $this->labels($failed)])]);
        }
        $on = count(array_unique(array_merge($already, $turned)));

        return [
            'next' => null,
            'summary' => trans_choice('{1} :on of :all channel on|[2,*] :on of :all channels on', count(InstanceCapability::CHANNELS), ['on' => $on, 'all' => count(InstanceCapability::CHANNELS)]),
            'reload' => false,
        ];
    }

    public function probe(?User $user): ?string
    {
        return (bool) rescue(function () {
            if (! Schema::hasTable('instance_capabilities')) {
                return false;
            }

            return DB::table('instance_capabilities')->where('is_self', true)->where('enabled', true)->whereNull('deleted_at')->exists();
        }, false, false) ? 'done' : null;
    }

    /** True while a governed channel can self-grant here (the check of selfGrantFounding). */
    private function governedOpen(): bool
    {
        return FoundingContext::isFounding();
    }

    /** The channels this box has on now. */
    private function onAlready(): array
    {
        return (array) rescue(function () {
            if (! Schema::hasTable('instance_capabilities')) {
                return [];
            }

            return DB::table('instance_capabilities')->where('is_self', true)->where('enabled', true)->whereNull('deleted_at')
                ->pluck('capability')->map(fn ($c) => (string) $c)->all();
        }, [], false);
    }

    /** The channel names for an error, from the channel config. */
    private function labels(array $caps): string
    {
        return ReaderLanguage::list(array_map(fn (string $cap) => \App\Support\Words::of((string) (config('mesh_channels.'.$cap.'.label') ?? $cap)), $caps));
    }

    /** The channels with their state. An empty list when the mesh tables cannot be read. */
    private function channels(bool $governedOpen): array
    {
        return (array) rescue(function () use ($governedOpen) {
            $out = [];
            foreach (app(MeshGateService::class)->channels() as $c) {
                $established = ($c['state'] ?? null) === MeshGateService::STATE_ESTABLISHED;
                $out[] = [
                    'capability' => (string) $c['capability'],
                    'label' => (string) ($c['label'] ?? $c['capability']),
                    'what' => (string) ($c['what'] ?? ''),
                    'governed' => InstanceCapability::isGoverned((string) $c['capability']),
                    'established' => $established,
                    'needs_setup' => ! (bool) ($c['ready'] ?? false),
                    // A governed channel that is not on and cannot self-grant here.
                    'locked' => ! $established && ! $governedOpen && InstanceCapability::isGoverned((string) $c['capability']),
                ];
            }

            return $out;
        }, [], false);
    }

    /** The founding window of the community: open until the community stamp, never on a mirror. */
    private function open(): bool
    {
        return (bool) rescue(function () {
            if (! Schema::hasTable('instance_settings')) {
                return false;
            }
            $row = DB::table('instance_settings')->first();
            if ($row === null) {
                return true;
            }
            if (isset($row->mirror_of_server_id) && $row->mirror_of_server_id !== null) {
                return false;
            }

            return property_exists($row, 'community_setup_completed_at') ? $row->community_setup_completed_at === null : $row->setup_completed_at === null;
        }, false, false);
    }

    private function shape(string $owner, array $channels, bool $open): array
    {
        return [
            'part' => 'roles',
            'owner' => $owner,
            'channels' => $channels,
            'open' => $open,
            'console_href' => '/operator/roles',
        ];
    }
}
