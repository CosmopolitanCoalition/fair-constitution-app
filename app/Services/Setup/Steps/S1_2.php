<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Node\FirstRun;
use App\Services\Node\FirstRunCheck;
use App\Services\Satellite\NodeKind;
use App\Support\DisplaySession;
use App\Support\LightInstall;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Setup flow S1.2 (W-0772): what kind of box this is. Box step, set once.
 *
 * Two cards: the main box for a person and the home (full), or a small helper box of a box the
 * person already has (satellite). One line of the hardware check, with the details in a fold.
 * A full box gets every kit (FirstRun::choose). A satellite keeps the kits NodeKind gives it and
 * stores the address of its main box. On a satellite or a light install community tools come
 * from a linked box: first_run.community_tools is 'linked', the answer of S3.4.
 */
class S1_2 extends BaseStepPage
{
    public function authorize(Request $request, array $ctx): bool
    {
        return DisplaySession::operator($request) || FirstRun::firstVisitor();
    }

    public function props(Request $request, array $ctx): array
    {
        $settings = FirstRun::available() ? FirstRun::peek() : null;
        $run = $settings === null ? [] : FirstRun::record($settings);
        $check = app(FirstRunCheck::class)->report();

        return $this->shape(
            NodeKind::current(),
            LightInstall::lightProfile(),
            $check,
            isset($run['main_box_url']) ? (string) $run['main_box_url'] : null,
            $this->probe(null) === 'done',
            NodeKind::available(),
        );
    }

    public function sample(array $ctx): array
    {
        $gb = 1073741824;
        $check = [
            'host' => ['cores' => 4, 'memory_total' => 8 * $gb, 'memory_free' => 5 * $gb, 'load' => 0.4,
                'disks' => [['id' => 'system', 'total' => 256 * $gb, 'free' => 180 * $gb]]],
            'container' => ['memory_limit' => null, 'cpu_limit' => null],
            'services' => [['id' => 'database', 'ok' => true], ['id' => 'cache', 'ok' => true], ['id' => 'queue', 'ok' => true], ['id' => 'storage', 'ok' => true]],
            'busy' => false,
            'can_run' => [
                ['id' => 'personal', 'state' => 'yes', 'need' => null, 'have' => null],
                ['id' => 'community', 'state' => 'yes', 'need' => 3 * $gb, 'have' => 5 * $gb],
                ['id' => 'backup', 'state' => 'yes', 'need' => 2 * $gb, 'have' => 180 * $gb],
            ],
        ];
        $satellite = ($ctx['box_kind'] ?? NodeKind::FULL) === NodeKind::SATELLITE;

        return $this->shape(
            $satellite ? NodeKind::SATELLITE : NodeKind::FULL,
            (bool) ($ctx['light'] ?? false),
            $check,
            $satellite ? 'https://home.example.org' : null,
            false,
            true,
        );
    }

    public function rules(Request $request, array $ctx): array
    {
        $kinds = NodeKind::available() ? NodeKind::KINDS : [NodeKind::FULL];

        return [
            'node_kind' => ['required', 'string', Rule::in($kinds)],
            'main_box_url' => ['nullable', 'required_if:node_kind,'.NodeKind::SATELLITE, 'string', 'url:http,https', 'max:255'],
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        if (FirstRun::wizardRunning()) {
            throw new HttpResponseException(response()->json(['error' => __('The community setup is running on this box.')], 409));
        }
        $kind = (string) $data['node_kind'];
        $satellite = $kind === NodeKind::SATELLITE;
        $user = $request->user();
        $actor = $user?->id === null ? null : (string) $user->id;

        if (NodeKind::available()) {
            app(NodeKind::class)->set($kind, $actor);
        }
        $firstRun = app(FirstRun::class);
        $settings = $firstRun->choose($kind, $actor);

        $values = [];
        if ($satellite || LightInstall::lightProfile()) {
            $values['community_tools'] = FirstRun::COMMUNITY_LINKED;
        }
        if ($satellite) {
            $values['main_box_url'] = rtrim(trim((string) $data['main_box_url']), '/');
        }
        if ($values !== []) {
            $settings = $firstRun->remember($values);
        }
        // An operator account made before this step is the node owner.
        if ($user !== null && (bool) $user->is_operator && $settings->first_run_owner_id === null) {
            $firstRun->claimOwner((string) $user->id);
        }

        return ['next' => '/setup/personal/account', 'summary' => $kind, 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        // A box that finished setup has its kind too, chosen or not: it cannot change here.
        $settings = FirstRun::peek();
        if ($settings !== null && $settings->isSetupComplete()) {
            return 'done';
        }

        return $settings !== null && FirstRun::available() && ! empty(FirstRun::record($settings)['kind_at']) ? 'done' : 'not_started';
    }

    /** The props of the kind part. */
    private function shape(string $kind, bool $light, array $check, ?string $mainBox, bool $locked, bool $satelliteOffered): array
    {
        $community = null;
        foreach ((array) ($check['can_run'] ?? []) as $row) {
            if (($row['id'] ?? null) === 'community') {
                $community = $row['state'] ?? null;
            }
        }

        return [
            'step' => 'kind',
            'steps' => FirstRun::STEPS,
            'node_kind' => $kind,
            'light' => $light,
            'check' => $check,
            'suggest_satellite' => $community === 'no',
            'main_box_url' => $mainBox,
            'locked' => $locked,
            'satellite_offered' => $satelliteOffered,
        ];
    }
}
