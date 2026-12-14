<?php

namespace App\Http\Controllers\Jurisdictions;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Controllers\Controller;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Services\Powers\AgeOfMajority;
use App\Services\Powers\PowerRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

/**
 * powers-age lane (W-0715, W-0716): the powers of one place.
 *
 * GET  /jurisdictions/{slug}/powers  Public. Each joint and reserved power, whether this place
 *      may use it and why, the age of majority that applies here, and the recent declarations
 *      and military allocations. Every read is bounded: one place by slug, its parent link, one
 *      EXISTS for a child place, and lists of at most 10 rows.
 * POST /legislatures/{legislature}/powers/{act}  A serving member files F-LEG-045, F-LEG-046 or
 *      F-LEG-047 through the engine. The role gates the act; reading the page needs nothing.
 */
class PowersController extends Controller
{
    /** The acts this page files, by the short name in the address. */
    public const ACTS = ['war' => 'F-LEG-045', 'allocation' => 'F-LEG-046', 'age' => 'F-LEG-047'];

    public function show(Request $request, string $slug, PowerRegistry $powers, AgeOfMajority $ages): Response
    {
        $place = DB::table('jurisdictions')->where('slug', $slug)->whereNull('deleted_at')->first(['id', 'name', 'slug', 'parent_id']);
        abort_if($place === null, 404);
        $id = (string) $place->id;
        $features = $powers->features($id) ?? ['has_constituents' => false, 'is_root' => false];

        $legislature = DB::table('legislatures')->where('jurisdiction_id', $id)->whereNull('deleted_at')
            ->where('status', Legislature::STATUS_ACTIVE)->first(['id', 'term_ends_on']);
        $member = $legislature !== null && $request->user() !== null
            && LegislatureMember::query()->where('legislature_id', $legislature->id)->where('user_id', (string) $request->user()->getKey())
                ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->exists();

        $setHere = $ages->stored()
            && DB::table('constitutional_settings')->where('jurisdiction_id', $id)->whereNotNull(AgeOfMajority::KEY)->exists();

        return Inertia::render('Jurisdictions/Powers', [
            'place' => ['id' => $id, 'name' => (string) $place->name, 'slug' => (string) $place->slug],
            'features' => $features,
            'powers' => $powers->listFor($id),
            'age_of_majority' => [
                'value' => $ages->forJurisdiction($id),
                'default' => AgeOfMajority::DEFAULT,
                'min' => AgeOfMajority::MIN,
                'max' => AgeOfMajority::MAX,
                'set_here' => $setHere,
            ],
            'legislature' => $legislature !== null ? [
                'id' => (string) $legislature->id,
                'term_ends_on' => $legislature->term_ends_on !== null ? substr((string) $legislature->term_ends_on, 0, 10) : null,
            ] : null,
            'declarations' => Schema::hasTable('war_declarations')
                ? DB::table('war_declarations')->where('jurisdiction_id', $id)->orderByDesc('declared_at')->limit(10)->get(['id', 'title', 'declared_at'])
                    ->map(fn ($d) => ['id' => (string) $d->id, 'title' => (string) $d->title, 'declared_at' => (string) $d->declared_at])->all()
                : [],
            'allocations' => Schema::hasTable('military_allocations')
                ? DB::table('military_allocations')->where('jurisdiction_id', $id)->orderByDesc('created_at')->limit(10)->get(['id', 'purpose', 'amount', 'ends_on', 'status', 'budget_id'])
                    ->map(fn ($a) => ['id' => (string) $a->id, 'purpose' => (string) $a->purpose, 'amount' => (string) $a->amount,
                        'ends_on' => substr((string) $a->ends_on, 0, 10), 'status' => (string) $a->status, 'budget_id' => (string) $a->budget_id])->all()
                : [],
            'can' => ['file' => $member],
        ]);
    }

    public function file(Request $request, Legislature $legislature, string $act, ConstitutionalEngine $engine): RedirectResponse
    {
        abort_unless(isset(self::ACTS[$act]), 404);
        $data = $request->validate(match ($act) {
            'war' => ['title' => 'required|string|max:200', 'statement' => 'required|string|max:10000'],
            'allocation' => ['purpose' => 'required|string|max:'.\App\Services\Powers\MilitaryAllocations::PURPOSE_MAX, 'amount' => ['required', 'regex:/^\d{1,16}(\.\d{1,2})?$/'], 'ends_on' => 'required|date_format:Y-m-d', 'currency_id' => 'nullable|uuid'],
            'age' => ['value' => 'required|integer'],
        });
        if ($act === 'age') {
            $data['value'] = (int) $data['value'];
        }
        if ($act === 'allocation') {
            $data['amount'] = (string) $data['amount'];
        }

        try {
            $engine->file(self::ACTS[$act], $request->user(), ['legislature_id' => (string) $legislature->id] + $data);
        } catch (ConstitutionalViolation $violation) {
            return back()->withErrors(['constitution' => $violation->getMessage().' ('.$violation->citation.')']);
        }

        return back()->with('status', match ($act) {
            'war' => __('The declaration is filed. A supermajority vote is open in the chamber.'),
            'allocation' => __('The allocation is drafted as a budget line. The chamber enacts it with the budget.'),
            'age' => __('The age of majority act is filed. A vote is open in the chamber.'),
        });
    }
}
