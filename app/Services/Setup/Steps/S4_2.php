<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Atlas\AtlasSettings;
use App\Support\DisplaySession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Setup flow S4.2 (W-0779): the map background. Offered on every box kind, light installs too.
 *
 * Four cards: a file on this box (works offline), a web map service (the owner types its address
 * and credit), both, or none (plain ground). The choice is saved where the Atlas reads it
 * (App\Services\Atlas\AtlasSettings::saveBasemap): 'file' and 'none' are the local mode, 'service'
 * the web mode, 'both' the two. 'none' stays the local mode with no file, which shows plain ground.
 * first_run.map_background keeps the card and the file size the owner picked.
 *
 * The file fetch with progress and resume is not built by this step: today the file is placed by
 * the shell script of the basemap. The page says so and names the sizes the code states.
 */
class S4_2 extends BaseStepPage
{
    /** The cards of this step. */
    public const CHOICES = ['file', 'service', 'both', 'none'];

    /** The file sizes the owner can pick. */
    public const SIZES = ['city', 'region', 'planet'];

    /** The Atlas mode each card saves. */
    private const MODE = ['file' => 'local', 'service' => 'web', 'both' => 'both', 'none' => 'local'];

    public function component(): string
    {
        return 'Setup/Steps/CommunityData';
    }

    public function part(): string
    {
        return 'background';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return DisplaySession::operator($request);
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
        $record = (array) (S3_4::answers()['map_background'] ?? []);
        $atlas = app(AtlasSettings::class);
        $basemap = (array) rescue(fn () => $atlas->basemap(), ['mode' => 'local', 'web_url' => null, 'attribution' => null], false);

        return [
            'choice' => $record['choice'] ?? null,
            'size' => $record['size'] ?? null,
            'web_url' => $basemap['web_url'] ?? null,
            'attribution' => $basemap['attribution'] ?? null,
            'sizes' => self::SIZES,
        ];
    }

    private function stepSample(array $ctx): array
    {
        return ['choice' => null, 'size' => null, 'web_url' => null, 'attribution' => null, 'sizes' => self::SIZES];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'choice' => ['required', 'string', Rule::in(self::CHOICES)],
            'size' => ['nullable', 'string', Rule::in(self::SIZES)],
            'web_url' => ['nullable', 'required_if:choice,service,both', 'string', 'max:500'],
            'attribution' => ['nullable', 'required_if:choice,service,both', 'string', 'max:300'],
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $choice = (string) $data['choice'];
        $mode = self::MODE[$choice];
        $atlas = app(AtlasSettings::class);
        $problem = $atlas->saveBasemap(
            (string) $request->user()->id,
            $mode,
            $mode === 'local' ? null : (string) ($data['web_url'] ?? ''),
            $mode === 'local' ? null : (string) ($data['attribution'] ?? ''),
        );
        if ($problem !== null) {
            throw new HttpResponseException(response()->json(['error' => __($problem)], 422));
        }
        S3_4::remember(['map_background' => [
            'choice' => $choice,
            'size' => in_array($choice, ['file', 'both'], true) ? ($data['size'] ?? null) : null,
            'at' => now()->toIso8601String(),
        ]]);

        return ['next' => null, 'summary' => $choice, 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        return ! empty(S3_4::answers()['map_background']['choice'] ?? null) ? 'done' : 'not_started';
    }
}
