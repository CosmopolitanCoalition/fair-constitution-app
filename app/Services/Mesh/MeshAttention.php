<?php

namespace App\Services\Mesh;

use App\Models\InstanceSettings;
use App\Models\User;
use App\Services\Backup\BackupStatus;
use App\Services\Credentials\DomainAssets;
use App\Services\Node\TlsSites;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-1116 - the one list "Needs your attention" of the mesh status page. It keeps nothing of its own:
 * each entry is read from the place that already knows it, so an entry goes when its cause goes.
 *
 *   no_contact   a linked node does not answer (NodeChecks)
 *   trust        a node does not accept our signature, or signs with a key we do not know
 *   trouble      the last message to a node did not get through
 *   waiting      messages wait for a node that answers
 *   refused      this node refused messages of another node in the last day (PeerRefusals)
 *   old_copy     a copy of our records on another node is behind
 *   backup       a backup or its check failed
 *   certificate  a certificate of this box ended, or ends soon
 *   domain       a domain must be renewed
 *   version      a linked node runs another version
 *   join         somebody asks to join, or a node asks to connect
 *
 * A stopped node makes one entry. What waits for it, and the copies on it, are told in that entry.
 *
 * Everybody signed in reads the kinds of OPEN: the page shows the same things below. The rest is for
 * the operator. Each entry is one title, one sentence that says what to do, and one page to open.
 */
class MeshAttention
{
    /** The kinds everybody signed in may read. */
    public const OPEN = ['no_contact', 'trust', 'trouble', 'waiting', 'refused'];

    /** The most entries of the list. The count names all of them. */
    public const LIMIT = 40;

    /** A message that waits longer than this for a node that answers is told. The senders try again every five minutes. */
    private const WAIT_MINUTES = 15;

    /** The renewal of a certificate starts 30 days before its end. With fewer days than this left, it did not succeed for a week. */
    private const CERTIFICATE_DAYS = 21;

    /** This many refused messages of senders nobody knows are told. Fewer are the usual noise of the internet. */
    private const STRANGER_COUNT = 20;

    private const TONES = ['bad' => 0, 'warn' => 1, 'info' => 2];

    private const LINKS_PAGE = '/settings/sharing?part=links';

    /**
     * How one node of the page stands now, in one word: answers, away, refused, trouble, unknown,
     * blocked, starting or ended.
     *
     * @param  array<string, mixed>  $node  a node of MeshHealth::view
     * @param  object|null  $check  its row of NodeChecks
     */
    public static function statusOf(array $node, ?object $check): string
    {
        if (($node['block'] ?? null) !== null) {
            return 'blocked';
        }
        if ($node['state'] !== 'linked') {
            return in_array($node['state'], ['merged', 'ended'], true) ? 'ended' : 'starting';
        }
        $answer = $node['last_answer_at'] ?? null;
        // An answer that is newer than the check wins: the node is back.
        if ($check !== null && $check->result !== 'answers' && ($answer === null || Carbon::parse($check->checked_at)->gte(Carbon::parse($answer)))) {
            return ['no_answer' => 'away', 'refused' => 'refused'][$check->result] ?? 'trouble';
        }

        return ['good' => 'answers', 'trouble' => 'trouble'][$node['health']] ?? ($check !== null && $check->result === 'answers' ? 'answers' : 'unknown');
    }

    /**
     * The list, the most serious first.
     *
     * @param  array<string, mixed>  $view  the view of MeshHealth, each node with its status
     * @return array{entries: list<array<string, mixed>>, count: int}
     */
    public function list(array $view, bool $operator, ?User $by = null): array
    {
        $out = $this->ofNodes($view['nodes'], $operator);
        array_push($out, ...$this->refusals($view['nodes']));
        if ($operator) {
            // Each source on its own. A fault in one never hides the others.
            foreach ([fn () => $this->copies($view), fn () => $this->backups(), fn () => $this->certificates(), fn () => $this->domains($by),
                fn () => $this->versions($view['nodes']), fn () => $this->joins()] as $source) {
                array_push($out, ...(array) rescue($source, []));
            }
        }
        usort($out, fn ($a, $b) => self::TONES[$a['tone']] <=> self::TONES[$b['tone']]);

        return ['entries' => array_slice($out, 0, self::LIMIT), 'count' => count($out)];
    }

    /** @param list<array<string, mixed>> $nodes @return list<array<string, mixed>> */
    private function ofNodes(array $nodes, bool $operator): array
    {
        $out = [];
        $since = now()->subMinutes(self::WAIT_MINUTES);
        foreach ($nodes as $n) {
            $name = ['name' => $n['name']];
            $count = (int) $n['waiting_count'];
            if ($n['status'] === 'away') {
                $text = __('Look if the box is switched on and has internet. It goes from this list by itself when it answers again.');
                if ($count > 0) {
                    $text .= ' '.__('Messages that wait for it: :count.', ['count' => $count]);
                }
                $out[] = $this->entry('no_contact', 'bad', __(':name does not answer', $name), $text, $n, $n['last_answer_at']);
            } elseif ($n['status'] === 'refused') {
                $out[] = $this->entry('trust', 'bad', __(':name does not accept this box', $name),
                    __('The trust between the two boxes ended on the other side, or a key changed. Talk to the owner of that box, then connect the boxes again.'), $n, $n['last_answer_at'], self::LINKS_PAGE);
            } elseif ($n['status'] === 'trouble') {
                $out[] = $this->entry('trouble', 'warn', __('The last message to :name did not get through', $name),
                    (string) ($n['last_error'] ?? '') ?: __('The box answers with something that is not expected. Look if it is up to date.'), $n, $n['last_error_at']);
            } elseif ($n['status'] !== 'blocked' && $n['status'] !== 'ended') {
                $old = array_filter($n['waiting'], fn ($w) => $w['oldest'] !== null && Carbon::parse($w['oldest'])->lt($since));
                if ($old !== []) {
                    $out[] = $this->entry('waiting', 'warn', __('Messages wait for :name', $name),
                        __('Messages that wait: :count.', ['count' => $count]).' '.($operator ? __('Press Retry this box. When they still wait, open the box and look at its last error.') : __('This box tries again by itself.')),
                        $n, min(array_column($old, 'oldest')));
                }
            }
        }

        return $out;
    }

    /** What this node refused in the last day, one entry for each node. @param list<array<string, mixed>> $nodes @return list<array<string, mixed>> */
    private function refusals(array $nodes): array
    {
        if (! PeerRefusals::ready()) {
            return [];
        }
        $names = array_column($nodes, null, 'server_id');
        $rows = DB::table('peer_refusals')->where('last_at', '>', now()->subDay())->where('reason', '!=', 'blocked')
            ->groupBy('server_id', 'reason')->selectRaw('server_id, reason, sum("count") as n, max(last_at) as at')->limit(500)->get();
        $by = [];
        foreach ($rows as $r) {
            $server = $r->server_id === null ? '' : (string) $r->server_id;
            // The node signed right after that: its key is the one this node knows, so the trust stands.
            $signed = $names[$server]['last_received_at'] ?? null;
            $key = $r->reason === 'bad_signature' && ($signed === null || Carbon::parse($signed)->lte(Carbon::parse($r->at)));
            $by[$server] ??= ['count' => 0, 'at' => '', 'key' => false];
            $by[$server]['count'] += (int) $r->n;
            $by[$server]['at'] = max($by[$server]['at'], (string) $r->at);
            $by[$server]['key'] = $by[$server]['key'] || $key;
        }
        $out = [];
        foreach ($by as $server => $sum) {
            $node = $names[$server] ?? null;
            $at = WaitingDeliveries::iso($sum['at']);
            if ($server === '' || $node === null) {
                if ($sum['count'] >= self::STRANGER_COUNT) {
                    $out[] = $this->entry('refused', 'info', __('Boxes that are not linked sent messages'),
                        trans_choice('{1} This box refused :count message in the last day. You need to do nothing.|[2,*] This box refused :count messages in the last day. You need to do nothing.', (int) $sum['count'], ['count' => $sum['count']]), null, $at, MeshHealth::PAGE.'#refused');
                }

                continue;
            }
            if ($node['status'] === 'blocked' || $node['status'] === 'refused') {
                continue; // told on its own already, or the owner of this box chose it
            }
            if ($node['status'] === 'away' && ! $sum['key']) {
                continue; // a stopped node is one entry; the list of refused messages still holds these
            }
            $out[] = $sum['key']
                ? $this->entry('trust', 'bad', __(':name signs with a key this box does not know', ['name' => $node['name']]),
                    __('The box may be installed again, or somebody uses its name. Ask its owner before you connect the boxes again.'), $node, $at, self::LINKS_PAGE)
                : $this->entry('refused', 'warn', __('This box refused messages of :name', ['name' => $node['name']]),
                    trans_choice('{1} This box refused :count message in the last day. The list of refused messages says why.|[2,*] This box refused :count messages in the last day. The list of refused messages says why.', (int) $sum['count'], ['count' => $sum['count']]), $node, $at, MeshHealth::PAGE.'#refused');
        }

        return $out;
    }

    /** Copies on other nodes that are behind. A copy on a stopped node is a part of the entry of that node. @return list<array<string, mixed>> */
    private function copies(array $view): array
    {
        $nodes = array_column($view['nodes'], null, 'server_id');
        $quiet = fn (string $server) => in_array($nodes[$server]['status'] ?? '', ['away', 'refused', 'blocked'], true);
        $title = fn (string $name) => __('A copy on :name is old', ['name' => $name]);
        $out = [];
        foreach ($view['copy']['to'] ?? [] as $c) {
            if ($c['last_error'] !== null && ! $quiet((string) $c['server_id'])) {
                $out[] = $this->entry('old_copy', 'warn', $title((string) $c['node']), __('The records of the communities did not arrive there.').' '.$c['last_error'],
                    $nodes[$c['server_id']] ?? null, WaitingDeliveries::iso($c['last_sent_at']), MeshHealth::PAGE.'#copies');
            }
        }
        if (Schema::hasTable('node_copy_homes') && Schema::hasTable('node_copies')) {
            $homes = DB::table('node_copy_homes')->where('status', 'active')->orderBy('created_at')->limit(50)->get();
            $newest = $homes->isEmpty() ? [] : DB::table('node_copies')->whereIn('home_id', $homes->pluck('id')->all())->where('status', 'confirmed')
                ->groupBy('home_id')->selectRaw('home_id, max(confirmed_at) as at')->pluck('at', 'home_id')->all();
            foreach ($homes as $h) {
                $at = $newest[$h->id] ?? null;
                // Two turns of its plan with no confirmed copy.
                if (Carbon::parse($at ?? $h->created_at)->lt(now()->subHours(2 * max(1, (int) $h->every_hours))) && ! $quiet((string) $h->peer_server_id)) {
                    $out[] = $this->entry('old_copy', 'warn', $title((string) ($h->peer_name ?: $h->peer_server_id)), $at === null
                        ? __('No backup of this box arrived there yet. Open the page of the copies and send one.')
                        : __('No new backup of this box arrived there in its time. Open the page of the copies and send one.'),
                        $nodes[(string) $h->peer_server_id] ?? null, WaitingDeliveries::iso($at), '/settings/node-care');
                }
            }
        }
        if (Schema::hasTable('replication_copies')) {
            $silent = max(1, (int) config('replication.no_answer_rounds', 3));
            $rows = DB::table('replication_copies')->where('status', 'active')->where(fn ($q) => $q->where('parts_bad', '>', 0)->orWhere('no_answer', '>=', $silent))
                ->groupBy('holder_server_id')->selectRaw('holder_server_id as s, count(*) as n')->limit(100)->get();
            foreach ($rows as $r) {
                if (! $quiet((string) $r->s)) {
                    $node = $nodes[(string) $r->s] ?? null;
                    $out[] = $this->entry('old_copy', 'warn', $title((string) ($node['name'] ?? $r->s)),
                        __('Copies of people and groups that did not pass their last check: :count. This box repairs them by itself. The owner of a copy sees it on the Copies page.', ['count' => (int) $r->n]),
                        $node, null, '/settings/copies');
                }
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function backups(): array
    {
        $what = ['people' => __('the people backup'), 'matrix' => __('the messages backup'), 'files' => __('the files backup')];

        return array_map(fn ($p) => $this->entry('backup', 'bad', $p['what'] === 'delivery'
            ? __('The copy of :what to the second place failed', ['what' => $what[$p['kind']] ?? __('a backup')])
            : __('The check of :what failed', ['what' => $what[$p['kind']] ?? __('a backup')]),
            __('Open the Backups page. It says why, and there you make a new one.'), null, $p['at'], '/node/backups'), app(BackupStatus::class)->health(false));
    }

    /** The certificates this box serves. @return list<array<string, mixed>> */
    private function certificates(): array
    {
        $out = [];
        foreach (app(TlsSites::class)->pairs() as $c) {
            $name = ['name' => $c['pattern']];
            $at = $c['expires_at'] > 0 ? Carbon::createFromTimestamp($c['expires_at'])->utc()->toIso8601String() : null;
            if (! $c['valid']) {
                $out[] = $this->entry('certificate', 'bad', __('The certificate of :name does not work', $name), $c['reason'].' '.__('Renew it on the page of the certificates.'), null, $at, '/operator/dns');
            } elseif ($c['expires_at'] < now()->addDays(self::CERTIFICATE_DAYS)->getTimestamp()) {
                $out[] = $this->entry('certificate', 'warn', __('The certificate of :name ends soon', $name),
                    __('The box renews it by itself, and that did not succeed yet. Renew it on the page of the certificates.'), null, $at, '/operator/dns');
            }
        }

        return $out;
    }

    /** The domains this person looks after. The domain of another person is not told. @return list<array<string, mixed>> */
    private function domains(?User $by): array
    {
        $out = [];
        foreach ($by === null ? [] : app(DomainAssets::class)->list($by) as $d) {
            $at = $d['can_manage'] ? $d['renews_at'] : null;
            if ($at === null || Carbon::parse($at)->gt(now()->addDays(DomainAssets::SOON_DAYS))) {
                continue;
            }
            $gone = Carbon::parse($at)->lte(now());
            $out[] = $this->entry('domain', $gone ? 'bad' : 'warn', $gone ? __('The domain :name was to be renewed', ['name' => $d['name']]) : __('The domain :name must be renewed soon', ['name' => $d['name']]),
                __('Renew it where you bought it. Then write the new date on the Domains page.'), null, $at, '/settings/domains');
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $nodes @return list<array<string, mixed>> */
    private function versions(array $nodes): array
    {
        $rules = InstanceSettings::current()->constitutionalVersion();
        $release = (string) config('cga.app_release');
        $out = [];
        foreach ($nodes as $n) {
            if ($n['state'] !== 'linked' || in_array($n['status'], ['blocked', 'away', 'refused'], true)) {
                continue; // what a stopped node ran before says nothing about now
            }
            [$r, $a] = [(string) ($n['rules_version'] ?? ''), (string) ($n['app_release'] ?? '')];
            if ($r !== '' && $r !== $rules) {
                $out[] = $this->entry('version', 'warn', __(':name counts by another version of the rules', ['name' => $n['name']]),
                    __('Some records do not go between the two boxes until both run the same version. Update the older box.'), $n, null, '/node/update');
            } elseif ($a !== '' && $release !== '' && $a !== $release) {
                $out[] = $this->entry('version', 'info', __(':name runs another version of the app', ['name' => $n['name']]),
                    __('That box: :theirs. This box: :ours. Update the older one when it suits you.', ['theirs' => $a, 'ours' => $release]), $n, null, '/node/update');
            }
        }

        return $out;
    }

    /** What waits for the yes of the operator. A request to a person or a group is told to that person or group. @return list<array<string, mixed>> */
    private function joins(): array
    {
        $out = [];
        if (Schema::hasTable('join_requests')) {
            $r = DB::table('join_requests')->where('status', 'pending')->where('kind', 'community')->whereIn('direction', ['incoming', 'local'])
                ->selectRaw('count(*) as n, min(created_at) as at')->first();
            if ((int) $r->n > 0) {
                $out[] = $this->entry('join', 'info', __('Somebody asks to join this box'), __('Requests that wait for your answer: :count.', ['count' => (int) $r->n]), null, WaitingDeliveries::iso($r->at), self::LINKS_PAGE);
            }
        }
        if (Schema::hasTable('node_connections')) {
            $r = DB::table('node_connections')->where('status', 'pending')->where('direction', 'incoming')->whereNull('confirmed_here_at')
                ->selectRaw('count(*) as n, min(created_at) as at')->first();
            if ((int) $r->n > 0) {
                $out[] = $this->entry('join', 'info', __('Another box asks to connect'), __('Requests that wait for your answer: :count.', ['count' => (int) $r->n]), null, WaitingDeliveries::iso($r->at), self::LINKS_PAGE);
            }
        }

        return $out;
    }

    /** @param array<string, mixed>|null $node @return array<string, mixed> */
    private function entry(string $kind, string $tone, string $title, string $text, ?array $node, ?string $at, ?string $href = null): array
    {
        return ['kind' => $kind, 'tone' => $tone, 'title' => $title, 'text' => trim($text), 'server_id' => $node['server_id'] ?? null, 'at' => $at,
            'href' => $href ?? MeshHealth::PAGE.'#box-'.($node['server_id'] ?? '')];
    }
}
