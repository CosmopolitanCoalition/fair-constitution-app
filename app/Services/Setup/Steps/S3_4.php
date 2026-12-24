<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Node\FirstRun;
use App\Services\Node\FirstRunCheck;
use App\Services\Node\NodeCapability;
use App\Support\DisplaySession;
use App\Support\LightInstall;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Setup flow S3.4 (W-0779): where the community tools run. Full box only, first owner.
 *
 * Three cards: host the community tools here (the default when the box has room), read them from
 * a linked box (shown when a link exists), or not now (the community part waits on the Finish
 * card with no end date). The answer is first_run.community_tools: 'host', 'linked' or 'later'.
 * It sets what stage 4 offers: 'host' opens S4.1, the other two go to S4.2 only.
 *
 * A satellite or a light install never sees this page: S1.2 stored 'linked' there. The handler
 * refuses those boxes too, with a sentence that names the box that holds the community data.
 *
 * The shared helpers of the stage 4 handlers live here as static methods: the first-run record,
 * the refusal of a box that holds no community data, and the name of the box that does.
 */
class S3_4 extends BaseStepPage
{
    /** The answers of this step. */
    public const TOOLS = ['host', FirstRun::COMMUNITY_LINKED, 'later'];

    public function component(): string
    {
        return 'Setup/Steps/CommunityData';
    }

    public function part(): string
    {
        return 'where';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        if (! DisplaySession::operator($request)) {
            return false;
        }
        if (self::boxHoldsNoData()) {
            self::refuse($request, self::holderSentence());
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
        $linked = self::linkedBoxes($request->user());
        $room = rescue(fn () => self::roomForCommunity(app(FirstRunCheck::class)->report()), null, false);

        return [
            'choice' => self::answers()['community_tools'] ?? null,
            'linked' => $linked,
            'room' => $room,
            'recommended' => $room === 'no' && $linked !== [] ? FirstRun::COMMUNITY_LINKED : 'host',
        ];
    }

    private function stepSample(array $ctx): array
    {
        return [
            'choice' => null,
            'linked' => [['server_id' => '00000000-0000-4000-8000-000000000001', 'name' => __('Home box')]],
            'room' => 'yes',
            'recommended' => 'host',
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return ['community_tools' => ['required', 'string', Rule::in(self::TOOLS)]];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $choice = (string) $data['community_tools'];
        self::remember(['community_tools' => $choice]);

        // 'host' goes on to S4.1. A box that reads from a linked box, or parked the community
        // part, goes to S4.2 only (design stage 4).
        return [
            'next' => $choice === 'host' ? null : '/setup/walk/S4.2',
            'summary' => $choice,
            'reload' => false,
        ];
    }

    public function probe(?User $user): ?string
    {
        $choice = self::answers()['community_tools'] ?? null;

        // 'Not now' keeps the community part open on the Finish card.
        return in_array($choice, ['host', FirstRun::COMMUNITY_LINKED], true) ? 'done' : 'not_started';
    }

    // ── Shared by the stage 4 handlers ──────────────────────────────────────────────────────

    /** The first-run record of the box, or an empty list. Never writes. */
    public static function answers(): array
    {
        $settings = FirstRun::available() ? FirstRun::peek() : null;

        return $settings === null ? [] : FirstRun::record($settings);
    }

    /** Writes keys of the first-run record. Safe to call twice. */
    public static function remember(array $values): void
    {
        if (FirstRun::available()) {
            app(FirstRun::class)->remember($values);
        }
    }

    /** True on a box that holds no community data: a light install or a satellite. */
    public static function boxHoldsNoData(): bool
    {
        return LightInstall::active();
    }

    /**
     * The sentence a box that holds no community data shows, naming the box that holds it: the
     * main box address of a satellite, else the first linked box, else 'your main box'.
     */
    public static function holderSentence(): string
    {
        return __('This box does not keep the community data. :box keeps it. Open the community pages there.', ['box' => self::holder()]);
    }

    /** The name of the box that holds the community data for this box. */
    public static function holder(): string
    {
        $main = self::answers()['main_box_url'] ?? null;
        if (is_string($main) && $main !== '') {
            $host = parse_url($main, PHP_URL_HOST);

            return is_string($host) && $host !== '' ? $host : $main;
        }
        $peer = rescue(function () {
            if (! Schema::hasTable('federation_peers')) {
                return null;
            }

            return DB::table('federation_peers')->whereNull('deleted_at')
                ->whereIn('status', ['trust_established', 'syncing', 'conflict_resolution', 'border_settled'])
                ->orderBy('created_at')->value('name');
        }, null, false);

        return is_string($peer) && trim($peer) !== '' ? trim($peer) : __('Your main box');
    }

    /** Stops the request with the sentence: JSON for a save, an error page for a page. */
    public static function refuse(Request $request, string $sentence): never
    {
        if ($request->expectsJson() || $request->isMethod('post')) {
            throw new HttpResponseException(response()->json(['error' => $sentence], 403));
        }
        abort(403, $sentence);
    }

    /**
     * The linked boxes that serve the community record, read from this box only (no other box is
     * asked here).
     *
     * @return list<array{server_id: string, name: string}>
     */
    public static function linkedBoxes(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        return (array) rescue(fn () => app(NodeCapability::class)->nodesServing('community_record', $user, false), [], false);
    }

    /** 'yes', 'tight' or 'no' from the hardware check row of the community part, or null. */
    public static function roomForCommunity(array $check): ?string
    {
        foreach ((array) ($check['can_run'] ?? []) as $row) {
            if (($row['id'] ?? null) === 'community') {
                return isset($row['state']) ? (string) $row['state'] : null;
            }
        }

        return null;
    }
}
