<?php

namespace App\Http\Controllers\Rooms;

use App\Http\Controllers\Controller;
use App\Services\Transcripts\MeetingTranscripts;
use App\Services\Transcripts\ServiceChoices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Work row W-1020 (ruling transcript-outside-service): the choice of the transcription service
 * and the translation service of each level. Every rule is in
 * App\Services\Transcripts\ServiceChoices; this class reads the request and answers.
 *
 *   GET   /transcript-services                  the person's own choice, the households the person heads,
 *                                               the communities the person may offer an account to
 *   POST  /transcript-services/person           the person's own choice
 *   POST  /transcript-services/household/{id}   the head of a household sets the choice of the household
 *   POST  /transcript-services/offer            a volunteer offers an own account to a community, or takes it back
 *   GET   /transcript-services/offers           the offers one community holds (for a motion of its legislature)
 *
 * The choice of a community is a decision of the community: an adopted motion of its legislature
 * (F-LEG-007, kind transcript_service). No address here writes it.
 */
class TranscriptServiceController extends Controller
{
    public function __construct(private readonly ServiceChoices $choices) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->choices->mine($request->user()));
    }

    public function person(Request $request): JsonResponse
    {
        $data = $request->validate($this->fields() + ['translate_incoming' => ['sometimes', 'boolean']]);

        return $this->answer(function () use ($request, $data) {
            $this->choices->setPerson($request->user(), $data);

            return $this->choices->mine($request->user());
        });
    }

    public function household(Request $request, string $household): JsonResponse
    {
        $data = $request->validate($this->fields());

        return $this->answer(function () use ($request, $household, $data) {
            $this->choices->setHousehold($request->user(), $household, $data);

            return $this->choices->mine($request->user());
        });
    }

    public function offer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'jurisdiction_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(ServiceChoices::KINDS)],
            'on' => ['required', 'boolean'],
        ]);

        return $this->answer(function () use ($request, $data) {
            $this->choices->offer($request->user(), $data['jurisdiction_id'], $data['kind'], (bool) $data['on']);

            return $this->choices->mine($request->user());
        });
    }

    public function offers(Request $request): JsonResponse
    {
        $data = $request->validate(['jurisdiction_id' => ['required', 'uuid']]);
        $offers = $this->choices->offers($data['jurisdiction_id']);
        $names = \App\Http\Presenters\CandidacyPanel::displayNames(array_values(array_unique(array_column($offers, 'user_id'))));

        return response()->json(['offers' => array_map(fn ($o) => ['id' => $o['id'], 'kind' => $o['kind'], 'by' => $names[$o['user_id']] ?? null], $offers)]);
    }

    /** @return array<string, mixed> */
    private function fields(): array
    {
        $means = Rule::in([MeetingTranscripts::BUILT_IN, MeetingTranscripts::PROVIDER]);

        return [
            'speech_means' => ['sometimes', $means],
            'translation_means' => ['sometimes', $means],
            'private_rooms_outside' => ['sometimes', 'boolean'],
        ];
    }

    private function answer(callable $act): JsonResponse
    {
        try {
            return response()->json($act());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
