<?php

namespace App\Http\Controllers\Civic;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Models\SocialSpace;
use App\Models\SocialSubforum;
use App\Models\SocialThread;
use App\Services\RoleService;
use App\Support\SurfaceMeta;
use App\Support\JurisdictionContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase K-1 — the halls of governance (FE). Deliberation tied to live governance objects. Opening a
 * thread (F-SOC-001) is OPEN to any player — even a visitor may take the floor (Art. I; corrected
 * 2026-06-27). Filing testimony (F-SOC-002 → the append-only public_records seal) stays a GOVERNANCE
 * act, residency-gated to those associated with the jurisdiction. Halls are append-only; threads that
 * have been sealed as testimony show their record back-pointer.
 */
class HallsController extends Controller
{
    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly RoleService $roles,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $associations = $user === null ? [] : $this->roles->associationsFor($user);
        $chainIds = array_column($associations, 'id');
        $selectedPlace = JurisdictionContext::requested($request);

        $threads = SocialThread::query()
            ->when($selectedPlace !== null, function ($q) use ($selectedPlace) {
                $spaceId = SocialSpace::query()->where('jurisdiction_id', $selectedPlace->id)
                    ->where('space_type', SocialSpace::TYPE_HALLS)->where('is_private', false)->value('id');

                return $spaceId === null ? $q->whereRaw('1 = 0') : $q->whereIn('subforum_id',
                    SocialSubforum::query()->where('space_id', $spaceId)->select('id'));
            }, fn ($query) => $query->whereHas('subforum.space', function ($q) use ($chainIds) {
                $q->where('space_type', SocialSpace::TYPE_HALLS)
                    ->where('is_private', false)
                    ->when($chainIds !== [], fn ($qq) => $qq->whereIn('jurisdiction_id', $chainIds));
            }))
            ->with(['posts' => fn ($q) => $q->orderBy('created_at')->limit(20), 'subforum.space'])
            ->orderByDesc('created_at')
            ->limit(30)
            ->get();

        return Inertia::render('Civic/Halls', [
            'jurisdictionContext' => $selectedPlace ? JurisdictionContext::for($selectedPlace) : null,
            'selectedPlace' => $selectedPlace ? JurisdictionContext::chip($selectedPlace) : null,
            'surface'       => SurfaceMeta::for('civic/halls'),
            'threads'       => $threads->map(fn (SocialThread $t) => [
                'id'              => (string) $t->id,
                'title'           => $t->title,
                'author_display'  => $t->author_display,
                'jurisdiction_id' => (string) ($t->subforum?->space?->jurisdiction_id),
                'sealed'          => $t->published_record_id !== null,
                'posts'          => $t->posts->map(fn ($p) => [
                    'id'             => (string) $p->id,
                    'author_display' => $p->author_display,
                    'body'           => $p->body,
                    'mine'           => $user !== null && (string) $p->author_user_id === (string) $user->getKey(),
                    'at'             => $p->created_at !== null ? \App\Support\ReaderLanguage::date($p->created_at, 'D, M j, Y g:i A') : null,
                ])->all(),
            ])->all(),
            'jurisdictions' => array_map(fn ($a) => [
                'id' => $a['id'], 'name' => $a['name'], 'adm_level' => $a['adm_level'],
            ], $associations),
            'isAssociated'  => $chainIds !== [],
        ]);
    }

    /** F-SOC-001 — open a deliberation thread in the halls. */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'jurisdiction_id' => ['required', 'uuid'],
            'title'           => ['required', 'string', 'max:300'],
            'body'            => ['required', 'string', 'max:20000'],
            'thread_id'       => ['nullable', 'uuid'],
        ]);

        $this->engine->file('F-SOC-001', $request->user(), [
            'jurisdiction_id' => $validated['jurisdiction_id'],
            'space_type'      => 'halls',
            'title'           => $validated['title'],
            'body'            => $validated['body'],
            'thread_id'       => $validated['thread_id'] ?? null,
        ]);

        return back()->with('status', __('Posted to the halls. File it as testimony to seal it into the append-only record (Art. II §2).'));
    }

    /** F-SOC-002 — seal your own hall post into the append-only public register. */
    public function fileTestimony(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'jurisdiction_id' => ['required', 'uuid'],
            'thread_id'       => ['required', 'uuid'],
            'post_id'         => ['required', 'uuid'],
        ]);

        $result = $this->engine->file('F-SOC-002', $request->user(), [
            'jurisdiction_id' => $validated['jurisdiction_id'],
            'thread_id'       => $validated['thread_id'],
            'post_id'         => $validated['post_id'],
        ]);

        $recordId = $result->recorded['record_id'] ?? null;

        return back()->with(
            'status',
            __('Testimony filed, sealed into the append-only record (Art. II §2).')
            .($recordId !== null ? ' '.__('Record :id.', ['id' => $recordId]) : '')
        );
    }
}
