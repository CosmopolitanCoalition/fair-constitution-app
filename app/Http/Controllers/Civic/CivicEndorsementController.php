<?php

namespace App\Http\Controllers\Civic;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Models\Endorsement;
use App\Services\Civic\CivicEndorsements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Lane civic-endorse (W-0700): public endorsements of a bill, a law, a referendum question, a
 * petition or a chamber vote.
 *
 *   GET  /civic-endorsements/{kind}/{id}            the list (paged) and what the viewer may do. Anyone may read.
 *   POST /civic-endorsements/{kind}/{id}            endorse, as a person or for an organization. F-IND-025.
 *   POST /civic-endorsements/{kind}/{id}/withdraw   withdraw an own endorsement. F-IND-026.
 *   GET  /civic-endorsements/given/{type}/{id}      what a person or an organization endorses. Anyone may read.
 *
 * Both acts go through the ConstitutionalEngine, so the audit chain records them as it records
 * an endorsement of a candidate.
 */
class CivicEndorsementController extends Controller
{
    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly CivicEndorsements $endorsements,
    ) {}

    public function index(Request $request, string $kind, string $id): JsonResponse
    {
        $subject = $this->endorsements->subject($kind, $id);
        abort_if($subject === null, 404);
        $cursor = $request->query('cursor');

        return response()->json([
            'subject' => [
                'kind' => $subject['kind'],
                'id' => $subject['id'],
                'title' => $subject['title'],
                'open' => $subject['open'],
                'href' => $subject['href'],
                'became_law' => $subject['became_law'],
            ],
            'list' => $this->endorsements->listFor($subject, is_string($cursor) ? $cursor : null),
            'viewer' => $this->endorsements->viewerState($subject, $request->user()),
        ]);
    }

    public function store(Request $request, string $kind, string $id): JsonResponse
    {
        $subject = $this->endorsements->subject($kind, $id);
        abort_if($subject === null, 404);
        $data = $request->validate([
            'organization_id' => ['nullable', 'uuid'],
            'statement' => ['nullable', 'string', 'max:2000'],
        ]);

        $result = $this->engine->file('F-IND-025', $request->user(), array_filter([
            'subject_type' => $subject['kind'],
            'subject_id' => $subject['id'],
            'organization_id' => $data['organization_id'] ?? null,
            'statement' => $data['statement'] ?? null,
            'jurisdiction_id' => $subject['jurisdiction_id'],
        ], fn ($v) => $v !== null));

        return response()->json(['ok' => true, 'endorsement_id' => $result->recorded['endorsement_id'] ?? null]);
    }

    public function withdraw(Request $request, string $kind, string $id): JsonResponse
    {
        $subject = $this->endorsements->subject($kind, $id);
        abort_if($subject === null, 404);
        $data = $request->validate(['organization_id' => ['nullable', 'uuid']]);

        $this->engine->file('F-IND-026', $request->user(), array_filter([
            'subject_type' => $subject['kind'],
            'subject_id' => $subject['id'],
            'organization_id' => $data['organization_id'] ?? null,
            'jurisdiction_id' => $subject['jurisdiction_id'],
        ], fn ($v) => $v !== null));

        return response()->json(['ok' => true]);
    }

    public function given(Request $request, string $type, string $id): JsonResponse
    {
        abort_unless(in_array($type, [Endorsement::ENDORSER_USER, Endorsement::ENDORSER_ORGANIZATION], true) && Str::isUuid($id), 404);
        $cursor = $request->query('cursor');

        return response()->json($this->endorsements->givenBy($type, $id, is_string($cursor) ? $cursor : null));
    }
}
