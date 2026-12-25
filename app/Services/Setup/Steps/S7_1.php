<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Node\Bundles;
use App\Services\Setup\Connect\ConnectStepPage;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Setup flow S7.1 (W-0781): tools to show first. Box step, asked of the owner.
 *
 * Tiles: one per bundle (Bundles::CATALOG). Each shows the memory and disk measured on this box
 * (Bundles::features); a tile whose programs need more memory than the host has free is marked
 * short. 'Every tool is already on the box. This only says which tools are active.' The chosen
 * tiles are installed for the node (Bundles::chooseFeatures). The bundles page with the part 'features'.
 */
class S7_1 extends ConnectStepPage
{
    public function component(): string
    {
        return 'Node/Bundles';
    }

    public function part(): string
    {
        return 'features';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return $this->owner($request);
    }

    public function props(Request $request, array $ctx): array
    {
        return ['part' => 'features', 'features' => app(Bundles::class)->features()] + $this->pageDefaults();
    }

    public function sample(array $ctx): array
    {
        $tiles = [];
        foreach (Bundles::CATALOG as $id => $bundle) {
            $tiles[] = ['id' => $id, 'name' => $bundle['name'], 'note' => $bundle['note'], 'kit' => $bundle['kit'], 'node' => 'open', 'on' => false,
                'programs' => [], 'memory_bytes' => null, 'memory_kind' => 'none', 'disk_bytes' => null, 'short' => false];
        }
        $light = (bool) ($ctx['light'] ?? false);

        return ['part' => 'features', 'features' => ['host' => ['memory_mb' => $light ? 1024 : 8192, 'memory_free_mb' => $light ? 300 : 5000, 'disk_free_gb' => 100], 'tiles' => $tiles]]
            + $this->pageDefaults();
    }

    public function rules(Request $request, array $ctx): array
    {
        return ['tiles' => ['present', 'array', 'max:'.count(Bundles::CATALOG)], 'tiles.*' => ['string', Rule::in(array_keys(Bundles::CATALOG))]];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $chosen = array_values(array_unique(array_map('strval', (array) $data['tiles'])));
        $problem = app(Bundles::class)->chooseFeatures($chosen, (string) $request->user()->id);
        if ($problem !== null) {
            throw new HttpResponseException(response()->json(['error' => __($problem)], 422));
        }

        return ['next' => null, 'summary' => trans_choice('{1} :count tool active|[2,*] :count tools active', count($chosen), ['count' => count($chosen)]), 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        $chosen = (bool) rescue(fn () => Schema::hasTable('node_bundles') && DB::table('node_bundles')->where('owner', Bundles::NODE)->exists(), false, false);

        return $chosen ? 'done' : null;
    }

    /** The props the bundles page always reads, empty in a step part. */
    private function pageDefaults(): array
    {
        return ['sets' => [], 'can_node' => true, 'bundles' => [], 'external' => [], 'host' => ['memory_mb' => null, 'disk_free_gb' => null], 'programs' => [], 'can_programs' => false];
    }
}
