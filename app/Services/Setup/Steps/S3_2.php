<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Federation\FederationDiscoveryService;
use App\Services\Federation\NearestNodeService;
use App\Services\Links\NodeConnect;
use App\Services\Node\BoxAddress;
use App\Services\Node\FirstRun;
use App\Services\Setup\Rehearsal\SampleAnswers;
use App\Services\Setup\Steps\Concerns\LinksABox;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow S3.2 (W-0780): find community boxes.
 *
 * 'Communities near you': a search box and a list with name, address and who runs it, each with
 * 'Ask to join'. 'Look on my home network' asks first. 'Know an address? Type it.' The search runs
 * over the public front doors, the directory of this box and, when asked, the home network
 * (FederationDiscoveryService::search). A box appears in a public list only when its owner
 * publishes it. Picking a box keeps its address for S3.3, where the box is linked and asked.
 */
class S3_2 extends BaseStepPage
{
    use LinksABox;

    /** The key in the first-run record that keeps the address picked here, for S3.3. */
    public const PICKED = 'community_url';

    public function part(): string
    {
        return 'search';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return DisplaySession::operator($request);
    }

    public function props(Request $request, array $ctx): array
    {
        // Only the local directory on page load: the front doors and the home network answer
        // through the search address, so the page opens at once. This box itself is never listed.
        $self = self::selfId();
        // One more than shown is read, so the list still holds 20 when this box is among them.
        $results = array_slice(array_values(array_map(fn (array $e) => ['name' => $e['name'], 'url' => $e['url'], 'server_id' => $e['server_id'], 'source' => 'directory',
            'accepting_joins' => true, 'runs' => $e['place']], array_filter(app(NearestNodeService::class)->directoryList(21),
                fn (array $e) => $self === '' || strtolower((string) $e['server_id']) !== $self))), 0, 20);

        return [
            'part' => $this->part(),
            'results' => $results,
            'search_url' => '/api/setup/join/search',
            'picked' => self::picked(),
            'lan_known' => self::lanRange() !== null,
        ];
    }

    public function sample(array $ctx): array
    {
        return [
            'part' => $this->part(),
            'results' => array_map(fn (array $c) => ['name' => $c['name'], 'url' => $c['address'], 'server_id' => null, 'source' => 'bootstrap',
                'accepting_joins' => true, 'runs' => $c['runs']], SampleAnswers::communities()),
            'search_url' => null,
            'picked' => null,
            'lan_known' => true,
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return ['address' => ['required', 'string', 'max:300']];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $base = NodeConnect::baseUrl((string) $data['address']);
        if ($base === null) {
            $this->refuse(__('Enter an address such as https://box.example.org.'));
        }
        app(FirstRun::class)->remember([self::PICKED => $base]);

        return ['next' => '/setup/walk/S3.3', 'summary' => $base, 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        if (Schema::hasTable('join_requests')
            && DB::table('join_requests')->where('kind', 'community')->where('direction', 'outgoing')->whereIn('status', ['pending', 'approved'])->exists()) {
            return 'done';
        }

        return self::picked() !== null ? 'done' : 'not_started';
    }

    /**
     * GET /api/setup/join/search: the search of the page. q narrows by name or address; lan=1 also
     * looks on the home network of this box. The box owner only.
     */
    public function search(Request $request): JsonResponse
    {
        abort_unless(DisplaySession::operator($request), 403, __('Only the owner of this box can search for community boxes.'));
        $d = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'lan' => ['nullable', 'boolean']]);
        $lan = (bool) ($d['lan'] ?? false);
        $range = $lan ? self::lanRange() : null;
        $out = app(FederationDiscoveryService::class)->search((string) ($d['q'] ?? ''), $lan && $range !== null, $range);
        if ($lan && $range === null) {
            $out['lan_error'] = __('This box does not know its home-network address.');
        }
        if ($out['lan_error'] !== null) {
            $out['lan_error'] = __($out['lan_error']);
        }

        return response()->json($out);
    }

    /** The server id of this box in lowercase, or an empty string when it has none yet. */
    private static function selfId(): string
    {
        try {
            return strtolower((string) (\App\Models\InstanceSettings::query()->value('server_id') ?? ''));
        } catch (\Throwable) {
            return '';
        }
    }

    /** The address picked on this page, or null. */
    public static function picked(): ?string
    {
        $settings = FirstRun::peek();
        $url = $settings !== null ? trim((string) (FirstRun::record($settings)[self::PICKED] ?? '')) : '';

        return $url !== '' ? $url : null;
    }

    /** The home network of this box as a /24 range, from its home-network address, or null. */
    public static function lanRange(): ?string
    {
        $lan = BoxAddress::lan();
        $host = $lan !== null ? (string) parse_url($lan, PHP_URL_HOST) : '';
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE) !== false) {
            return null;
        }
        $parts = explode('.', $host);

        return $parts[0].'.'.$parts[1].'.'.$parts[2].'.0/24';
    }
}
