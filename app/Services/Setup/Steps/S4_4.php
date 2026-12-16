<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Media\MediaLibraryService;
use App\Services\Media\MediaPullPlanner;
use App\Support\DisplaySession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Setup flow S4.4 (W-0779): teaching films. Deeper branch, full box only.
 *
 * 'Films about the constitution, about 54.8 GB: stream from the website, copy to this box, or
 * skip.' The answer is first_run.films. 'copy' starts the existing film copy from the website
 * (MediaPullPlanner, the same run the wizard Step 2 starts). A halted copy resumes instead, and a
 * running copy is left alone: a copy is never started twice. The copy shows on the Downloads card.
 *
 * Probe: 'running' while the film copy runs, 'done' once a choice is saved, else 'not_started'.
 */
class S4_4 extends BaseStepPage
{
    /** The cards of this step. */
    public const CHOICES = ['stream', 'copy', 'skip'];

    public function component(): string
    {
        return 'Setup/Steps/CommunityData';
    }

    public function part(): string
    {
        return 'films';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        if (! DisplaySession::operator($request)) {
            return false;
        }
        if (S3_4::boxHoldsNoData()) {
            S3_4::refuse($request, S3_4::holderSentence());
        }

        return true;
    }

    /** The props of the page. The part rides with them until setupSteps.json names it (lane core). */
    public function props(Request $request, array $ctx): array
    {
        return ['part' => $this->part()] + $this->stepProps($request, $ctx);
    }

    public function sample(array $ctx): array
    {
        return ['part' => $this->part()] + $this->stepSample($ctx);
    }

    private function stepProps(Request $request, array $ctx): array
    {
        return [
            'choice' => S3_4::answers()['films']['choice'] ?? null,
            'films' => S4_3::films(),
            'library_present' => (bool) rescue(fn () => app(MediaLibraryService::class)->present(), false, false),
        ];
    }

    private function stepSample(array $ctx): array
    {
        return ['choice' => null, 'films' => null, 'library_present' => false];
    }

    public function rules(Request $request, array $ctx): array
    {
        return ['choice' => ['required', 'string', Rule::in(self::CHOICES)]];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $choice = (string) $data['choice'];
        if ($choice === 'copy') {
            $planner = app(MediaPullPlanner::class);
            $active = $planner->activePull();
            if ($active !== null && $active->status === 'halted') {
                // A halted copy resumes. A copy is never started twice.
                try {
                    $planner->resume($active);
                } catch (\Throwable $e) {
                    report($e);

                    throw new HttpResponseException(response()->json(['error' => __('The film copy could not start. Try again later.')], 422));
                }
            } elseif ($active === null) {
                try {
                    $pull = $planner->create(
                        source: 'web',
                        subjects: null,
                        kinds: ['master', 'audio', 'captions'],
                        sourceRef: app(MediaLibraryService::class)->websiteBase(),
                        initiatorUserId: $request->user()?->id,
                        options: ['via' => 'setup_s4_4'],
                    );
                    $planner->dispatchPending($pull);
                } catch (\Throwable $e) {
                    report($e);

                    throw new HttpResponseException(response()->json(['error' => __('The film copy could not start. Try again later.')], 422));
                }
            }
        }
        S3_4::remember(['films' => ['choice' => $choice, 'at' => now()->toIso8601String()]]);

        return ['next' => null, 'summary' => $choice, 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        if ((S4_3::films()['status'] ?? null) === 'running') {
            return 'running';
        }

        return ! empty(S3_4::answers()['films']['choice'] ?? null) ? 'done' : 'not_started';
    }
}
