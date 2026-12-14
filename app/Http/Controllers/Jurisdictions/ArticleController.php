<?php

namespace App\Http\Controllers\Jurisdictions;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Models\Jurisdiction;
use App\Models\Legislature;
use App\Models\MultiJurisdictionVote;
use App\Services\Executive\ExecutiveFormationService;
use App\Services\Jurisdictions\AdditionalArticleService;
use App\Support\JurisdictionContext;
use App\Support\SurfaceMeta;
use App\Support\ViewerSeats;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane exec-articles (W-0714): the additional articles of a place.
 *
 *   GET  /jurisdictions/{slug}/articles   public: articles, version history, proposals
 *   POST /jurisdictions/{id}/articles     a serving member proposes (F-LEG-040)
 *   POST /constituent-votes/{process}/open
 *        a member of a constituent chamber opens that chamber's decision
 *        (F-LEG-040 for an article vote, F-LEG-015 for an office alteration)
 *
 * Reading is open to everyone. A seat gates the actions only. Every act is
 * filed through the ConstitutionalEngine, so it is checked and recorded in
 * the audit log.
 */
final class ArticleController extends Controller
{
    /** The form that opens a constituent chamber's decision, per vote kind. */
    private const CONSENT_FORMS = [
        'additional_articles' => 'F-LEG-040',
        'exec_office_alter' => 'F-LEG-015',
    ];

    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly AdditionalArticleService $articles,
        private readonly ExecutiveFormationService $formation,
    ) {}

    public function show(Request $request, Jurisdiction $jurisdiction): Response
    {
        $legislature = $this->legislatureOf($jurisdiction);
        $data = $this->articles->forJurisdiction((string) $jurisdiction->id);
        $seats = ViewerSeats::byJurisdiction($request->user());

        // A pending constituent decision this viewer can move to a vote.
        $proposals = array_map(function (array $row) use ($seats) {
            $row['open_consent_as'] = null;
            foreach ($row['process']['pending_jurisdiction_ids'] ?? [] as $jid) {
                if (isset($seats[$jid]) && ($row['process']['status'] ?? null) === 'open') {
                    $row['open_consent_as'] = $seats[$jid];
                    break;
                }
            }
            unset($row['process']['pending_jurisdiction_ids']);

            return $row;
        }, $data['proposals']);

        $constituents = $legislature !== null ? count($this->formation->constituentJurisdictionIds($legislature)) : 0;

        return Inertia::render('Jurisdictions/Articles', [
            'surface' => SurfaceMeta::for('jurisdictions/place'),
            'jurisdictionContext' => JurisdictionContext::for($jurisdiction),
            'place' => [
                'id' => (string) $jurisdiction->id,
                'name' => $jurisdiction->name,
                'href' => '/jurisdictions/'.($jurisdiction->slug ?? $jurisdiction->id),
            ],
            'legislature' => $legislature !== null ? [
                'id' => (string) $legislature->id,
                'chamber_href' => '/legislatures/'.$legislature->id.'/chamber',
            ] : null,
            'path' => $legislature === null ? null : ($constituents > 0 ? 'constituents' : 'chamber'),
            'constituentCount' => $constituents,
            'articles' => $data['articles'],
            'proposals' => $proposals,
            'can' => [
                'propose' => $legislature !== null && isset($seats[(string) $jurisdiction->id]) && $seats[(string) $jurisdiction->id] === (string) $legislature->id,
            ],
            'storeUrl' => '/jurisdictions/'.$jurisdiction->id.'/articles',
        ]);
    }

    public function store(Request $request, Jurisdiction $jurisdiction): RedirectResponse
    {
        $data = $request->validate([
            'article_action' => ['required', Rule::in(['add', 'amend', 'repeal'])],
            'law_id' => ['nullable', 'uuid'],
            'title' => ['nullable', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:30000'],
            'settings' => ['nullable', 'array', 'max:20'],
            'settings.*' => ['nullable', 'string', 'max:100'],
        ]);

        $legislature = $this->legislatureOf($jurisdiction);
        abort_if($legislature === null, 404);

        $this->engine->file('F-LEG-040', $request->user(), [
            'action' => 'propose',
            'article_action' => $data['article_action'],
            'law_id' => $data['law_id'] ?? null,
            'title' => $data['title'] ?? '',
            'body' => $data['body'] ?? '',
            'provisions' => array_filter(['settings' => array_filter((array) ($data['settings'] ?? []), fn ($v) => $v !== null && $v !== '')]),
            'legislature_id' => (string) $legislature->id,
            'jurisdiction_id' => (string) $jurisdiction->id,
        ]);

        return redirect('/jurisdictions/'.($jurisdiction->slug ?? $jurisdiction->id).'/articles')
            ->with('status', __('Proposal filed. Its vote and progress appear below.'));
    }

    public function openConsent(Request $request, MultiJurisdictionVote $process): RedirectResponse
    {
        $form = self::CONSENT_FORMS[$process->kind] ?? null;
        abort_if($form === null, 404);

        $legislatureId = (string) $request->validate(['legislature_id' => ['required', 'uuid']])['legislature_id'];
        $legislature = Legislature::query()->find($legislatureId);
        abort_if($legislature === null, 404);
        abort_unless($process->consents()->where('jurisdiction_id', $legislature->jurisdiction_id)->exists(), 404);

        $this->engine->file($form, $request->user(), [
            'action' => 'open_constituent_consent',
            'process_id' => (string) $process->id,
            'legislature_id' => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
        ]);

        return back()->with('status', __('The decision of your legislature is open for its members to vote.'));
    }

    private function legislatureOf(Jurisdiction $jurisdiction): ?Legislature
    {
        return Legislature::query()
            ->where('jurisdiction_id', (string) $jurisdiction->id)
            ->where('status', '!=', 'dissolved')
            ->orderBy('created_at')
            ->first();
    }
}
