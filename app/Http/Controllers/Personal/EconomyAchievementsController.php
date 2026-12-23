<?php

namespace App\Http\Controllers\Personal;

use App\Domain\Achievements\AchievementCatalog;
use App\Http\Controllers\Controller;
use App\Services\Milestones\EconomyAchievements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane milestones (W-0706): a person's own economy achievements, and the choice to show one.
 *
 * Only the signed-in person reads their own list. Each row can be shown on the person's
 * profile or kept private. Private is the default. Showing one is a display choice of the
 * person; it grants nothing and changes no record of the economy.
 */
class EconomyAchievementsController extends Controller
{
    public function __construct(private readonly EconomyAchievements $achievements)
    {
    }

    public function page(Request $request)
    {
        return Inertia::render('Personal/EconomyAchievements', $this->state((string) $request->user()->id));
    }

    public function data(Request $request): JsonResponse
    {
        return response()->json($this->state((string) $request->user()->id));
    }

    /** PUT /settings/economy-achievements/{key} {shown: bool} */
    public function display(Request $request, string $key): JsonResponse
    {
        $d = $request->validate(['shown' => 'required|boolean']);
        $uid = (string) $request->user()->id;
        if (! str_starts_with($key, 'ACH-ECO-') || ! AchievementCatalog::has($key)
            || ! $this->achievements->setShown($uid, $key, (bool) $d['shown'])) {
            return response()->json(['message' => __('You have not earned this achievement yet.')], 404);
        }

        return response()->json($this->state($uid));
    }

    /** @return array{earned: list<array<string, mixed>>, catalog: list<array{key: string, title_key: string}>} */
    private function state(string $userId): array
    {
        $catalog = [];
        foreach (array_keys(AchievementCatalog::AWARDS) as $key) {
            if (str_starts_with($key, 'ACH-ECO-')) {
                $catalog[] = ['key' => $key, 'title_key' => AchievementCatalog::get($key)['title_key']];
            }
        }

        return ['earned' => $this->achievements->mine($userId), 'catalog' => $catalog];
    }
}
