<?php

namespace App\Services\Setup\Steps;

use App\Models\InstanceCapability;
use App\Models\User;
use App\Services\Federation\CapabilityService;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\MeshGateService;
use App\Services\Identity\MeshRoleGrantService;
use App\Support\DisplaySession;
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
 * CapabilityService::registerSelf. A channel that fails is reported, the others stay on.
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

        return $this->shape((string) ($user?->display_name ?: $user?->name ?: ''), $this->channels(), $this->open());
    }

    public function sample(array $ctx): array
    {
        $channels = [];
        foreach (InstanceCapability::CHANNELS as $cap) {
            $governed = InstanceCapability::isGoverned($cap);
            $channels[] = [
                'capability' => $cap,
                'label' => (string) (config('mesh_channels.'.$cap.'.label') ?? $cap),
                'what' => (string) (config('mesh_channels.'.$cap.'.what') ?? ''),
                'governed' => $governed,
                'established' => false,
                'needs_setup' => in_array($cap, ['broker.dns', 'broker.tls', 'matrix.homeserver', 'voice.sfu'], true),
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
        $wanted = $data['mode'] === 'all'
            ? InstanceCapability::CHANNELS
            : array_values(array_unique(array_map('strval', (array) ($data['capabilities'] ?? []))));

        app(InstanceIdentityService::class)->ensureIdentity();
        $on = 0;
        $failed = [];
        foreach ($wanted as $cap) {
            try {
                if (InstanceCapability::isGoverned($cap)) {
                    app(MeshRoleGrantService::class)->selfGrantFounding($cap);
                } else {
                    app(CapabilityService::class)->registerSelf($cap);
                }
                $on++;
            } catch (\Throwable $e) {
                $failed[] = $cap;
            }
        }
        if ($on === 0 && $failed !== []) {
            throw ValidationException::withMessages(['capabilities' => __('No channel could be turned on: :list', ['list' => implode(', ', $failed)])]);
        }

        return [
            'next' => null,
            'summary' => __(':on of :all channels on', ['on' => $on, 'all' => count($wanted)]),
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

    /** The channels with their state. An empty list when the mesh tables cannot be read. */
    private function channels(): array
    {
        return (array) rescue(function () {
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
