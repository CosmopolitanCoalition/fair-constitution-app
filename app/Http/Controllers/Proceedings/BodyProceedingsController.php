<?php

namespace App\Http\Controllers\Proceedings;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\Proceedings\BodyProceedings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane org-proceedings (W-0697, W-0699). The proceedings page of an organization or a household:
 * its motions with each member's vote, its recorded meetings with minutes, and its internal
 * disputes. Every act files a form through the ConstitutionalEngine (F-ORG-012, 013, 014).
 *
 * Reading: a member reads the whole record. Anyone reads motions and meetings of a body that chose
 * public proceedings. A signed-in person who is not a member of a private body sees the page with
 * no record. A signed-out visitor of a private body is refused.
 *
 * Work row W-0892: the board of an organization has the same page for its own meetings and motions,
 * at the address of its organization. The people with a seat on the board vote there.
 */
class BodyProceedingsController extends Controller
{
    /** The forms a page act may file, by the word the page sends. */
    private const FORMS = ['motion' => 'F-ORG-012', 'meeting' => 'F-ORG-013', 'dispute' => 'F-ORG-014'];

    public function __construct(
        private readonly BodyProceedings $proceedings,
        private readonly ConstitutionalEngine $engine,
    ) {}

    public function organization(Request $request, string $organization): Response|JsonResponse
    {
        return $this->show($request, BodyProceedings::ORGANIZATION, $organization);
    }

    public function board(Request $request, string $organization): Response|JsonResponse
    {
        return $this->show($request, BodyProceedings::BOARD, $this->boardOf($organization), $organization);
    }

    public function household(Request $request, string $household): Response|JsonResponse
    {
        return $this->show($request, BodyProceedings::HOUSEHOLD, $household);
    }

    public function actOrganization(Request $request, string $organization): JsonResponse|RedirectResponse
    {
        return $this->act($request, BodyProceedings::ORGANIZATION, $organization);
    }

    public function actBoard(Request $request, string $organization): JsonResponse|RedirectResponse
    {
        return $this->act($request, BodyProceedings::BOARD, $this->boardOf($organization));
    }

    public function actHousehold(Request $request, string $household): JsonResponse|RedirectResponse
    {
        return $this->act($request, BodyProceedings::HOUSEHOLD, $household);
    }

    private function show(Request $request, string $type, string $id, ?string $organization = null): Response|JsonResponse
    {
        $body = $this->proceedings->body($type, $id);
        abort_if($body === null, 404);
        $view = $this->proceedings->view($body, $request->user());
        abort_if($request->user() === null && ! $view['can']['read'], 403, __('The proceedings of this body are private to its members.'));
        if ($request->wantsJson()) {
            return response()->json($view);
        }

        return Inertia::render('Proceedings/Body', [
            'proceedings' => $view,
            'actHref' => $type === BodyProceedings::BOARD ? '/organizations/'.$organization.'/board-proceedings' : $this->base($type, $id),
            // An organization changes its own rules through its settings act (F-ORG-001).
            'settingsHref' => $type === BodyProceedings::ORGANIZATION ? '/organizations/'.$id.'/settings' : null,
            'backHref' => match ($type) {
                BodyProceedings::ORGANIZATION => '/organizations/'.$id,
                BodyProceedings::BOARD => '/organizations/'.$organization.'/board-elections',
                default => '/household',
            },
        ]);
    }

    private function act(Request $request, string $type, string $id): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'form' => ['required', 'string', 'in:'.implode(',', array_keys(self::FORMS))],
            'action' => ['required', 'string', 'max:32'],
            'text' => ['nullable', 'string', 'max:4000'],
            'meeting_id' => ['nullable', 'uuid'],
            'motion_id' => ['nullable', 'uuid'],
            'value' => ['nullable', 'string', 'in:yes,no,abstain'],
            'title' => ['nullable', 'string', 'max:160'],
            'agenda' => ['nullable', 'array', 'max:30'],
            'agenda.*' => ['nullable', 'string', 'max:300'],
            'statement' => ['nullable', 'string', 'max:8000'],
            'against_user_id' => ['nullable', 'uuid'],
            'case_id' => ['nullable', 'uuid'],
            'hearers' => ['nullable', 'array', 'max:9'],
            'hearers.*' => ['uuid'],
            'outcome' => ['nullable', 'string', 'max:8000'],
            'motion_rule' => ['nullable', 'string', 'in:'.implode(',', BodyProceedings::RULES)],
            'is_public' => ['nullable', 'boolean'],
        ]);
        $body = $this->proceedings->body($type, $id);
        abort_if($body === null, 404);
        if ($data['action'] === 'set_household_rules' && $type !== BodyProceedings::HOUSEHOLD) {
            return $this->refused($request, __('An organization changes its rules in its settings.'));
        }
        // A motion, meeting or dispute named by id must belong to the body of this page.
        foreach (['motion_id' => 'body_motions', 'meeting_id' => 'body_meetings', 'case_id' => 'body_cases'] as $field => $table) {
            if (! empty($data[$field]) && ! DB::table($table)->where('id', $data[$field])->where('body_type', $type)->where('body_id', $body['id'])->exists()) {
                return $this->refused($request, __('That item does not belong to this body.'));
            }
        }
        $payload = array_filter($data, fn ($v) => $v !== null && $v !== '') + ['body_type' => $type, 'body_id' => $body['id']];
        unset($payload['form']);
        if ($body['jurisdiction_id'] !== null) {
            $payload['jurisdiction_id'] = $body['jurisdiction_id'];
        }
        try {
            $result = $this->engine->file(self::FORMS[$data['form']], $request->user(), $payload);
        } catch (ConstitutionalViolation $e) {
            return $this->refused($request, $e->getMessage());
        }
        if ($request->wantsJson()) {
            return response()->json(['ok' => true, 'result' => $result->recorded,
                'proceedings' => $this->proceedings->view($body, $request->user())]);
        }

        return back();
    }

    /** The current board of an organization. */
    private function boardOf(string $organization): string
    {
        $board = Str::isUuid($organization) ? Organization::query()->whereKey($organization)->value('board_id') : null;
        abort_if($board === null, 404);

        return (string) $board;
    }

    private function refused(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['ok' => false, 'message' => $message], 422);
        }

        return back()->withErrors(['proceedings' => $message]);
    }

    private function base(string $type, string $id): string
    {
        return $type === BodyProceedings::ORGANIZATION ? '/organizations/'.$id.'/proceedings' : '/household/'.$id.'/proceedings';
    }
}
