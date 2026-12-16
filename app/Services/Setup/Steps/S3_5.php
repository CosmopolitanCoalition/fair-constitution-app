<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Node\ReachDocument;
use App\Services\Node\ZoneData;
use App\Services\Setup\Rehearsal\SampleAnswers;
use App\Services\Setup\Steps\Concerns\LinksABox;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Setup flow S3.5 (W-0780): your box name in the community tree, for example
 * home.<your-place>.<root>, with an edit field.
 *
 * The suggestion comes from the place tree (ZoneData::suggestName): the tree name of a linked
 * community box, else the home place of the owner, else the mesh root. The name is saved as the
 * tree name of this box (ReachDocument::setTreeName). The zone stays data and files; no DNS
 * server starts. Shown after a community link exists; the page says so when none exists yet.
 */
class S3_5 extends BaseStepPage
{
    use LinksABox;

    public function part(): string
    {
        return 'tree_name';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return DisplaySession::operator($request);
    }

    public function props(Request $request, array $ctx): array
    {
        $user = $request->user();

        return [
            'part' => $this->part(),
            'name' => app(ReachDocument::class)->treeName(),
            'suggestion' => app(ZoneData::class)->suggestName($user !== null ? (string) $user->id : null),
            'linked' => Schema::hasTable('peer_links')
                && DB::table('peer_links')->where('kind', 'community')->where('direction', 'outgoing')->where('status', 'active')->exists(),
        ];
    }

    public function sample(array $ctx): array
    {
        return ['part' => $this->part(), 'name' => null, 'suggestion' => SampleAnswers::box()['link_name'].'.riverside.example', 'linked' => true];
    }

    public function rules(Request $request, array $ctx): array
    {
        return ['name' => ['required', 'string', 'max:255']];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        try {
            $saved = app(ReachDocument::class)->setTreeName((string) $data['name'], $request->user() !== null ? (string) $request->user()->id : null);
        } catch (InvalidArgumentException $e) {
            $this->refuse($e->getMessage());
        }

        return $this->onward($saved);
    }

    public function probe(?User $user): ?string
    {
        return app(ReachDocument::class)->treeName() !== null ? 'done' : 'not_started';
    }
}
