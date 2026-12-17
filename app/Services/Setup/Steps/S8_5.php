<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Node\FirstRun;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Setup flow S8.5 (W-0788): host for other boxes. Host step, deeper branch.
 *
 * 'Let other boxes join your community?' Two cards: approve each box (the default) or open.
 * The answer is stored in the first run record of the box (first_run.host_join). The requests of
 * other boxes wait in the operator's queue (/operator/mesh) either way today: the join intake
 * (MirrorService::requestAdoption) reads no policy yet.
 */
class S8_5 extends BaseStepPage
{
    public const POLICIES = ['approve', 'open'];

    public const DEFAULT = 'approve';

    public function component(): string
    {
        return S8_1::COMPONENT;
    }

    public function part(): string
    {
        return 'host';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return DisplaySession::operator($request);
    }

    public function props(Request $request, array $ctx): array
    {
        return $this->shape($this->stored() ?? self::DEFAULT, $this->waiting());
    }

    public function sample(array $ctx): array
    {
        return $this->shape(self::DEFAULT, 0);
    }

    public function rules(Request $request, array $ctx): array
    {
        return ['policy' => ['required', 'string', Rule::in(self::POLICIES)]];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $policy = (string) $data['policy'];
        app(FirstRun::class)->remember(['host_join' => $policy, 'host_join_at' => now()->toIso8601String()]);

        return [
            'next' => null,
            'summary' => $policy === 'open' ? __('Other boxes join openly') : __('You approve each box'),
            'reload' => false,
        ];
    }

    public function probe(?User $user): ?string
    {
        return $this->stored() !== null ? 'done' : null;
    }

    /** The stored answer, or null. */
    private function stored(): ?string
    {
        $value = rescue(function () {
            if (! FirstRun::available()) {
                return null;
            }
            $settings = FirstRun::peek();

            return $settings === null ? null : (FirstRun::record($settings)['host_join'] ?? null);
        }, null, false);

        return in_array($value, self::POLICIES, true) ? $value : null;
    }

    /** The join requests of other boxes that wait for the owner. */
    private function waiting(): int
    {
        return (int) rescue(function () {
            if (! Schema::hasTable('cluster_adoption_requests')) {
                return 0;
            }

            return DB::table('cluster_adoption_requests')->where('status', 'pending')->count();
        }, 0, false);
    }

    private function shape(string $policy, int $waiting): array
    {
        return [
            'part' => 'host',
            'policy' => $policy,
            'policies' => self::POLICIES,
            'waiting' => $waiting,
            'queue_href' => '/operator/mesh',
        ];
    }
}
