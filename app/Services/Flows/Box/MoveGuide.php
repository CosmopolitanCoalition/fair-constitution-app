<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Sites\Move\SiteMoves;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\Sites;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;

/**
 * W-1037: the services of the guide move-site. On the old box the guide makes the file of a site. On
 * the new box it reads how far the site is: the file, the keys to set again, the domain names and the
 * publish. Practice reads a made-up sample and makes no file.
 */
final class MoveGuide
{
    public function __construct(private readonly SiteMoves $moves, private readonly Sites $sites) {}

    /** @param  array<string, mixed>  $p */
    public function run(string $id, FlowHolder $holder, array $p): array
    {
        $a = (array) ($p['answers'] ?? []);

        return match ($id) {
            'move.pack' => $this->pack($holder, (string) ($p['site_id'] ?? '')),
            'move.file' => $this->file($holder, (string) ($a['site']['id'] ?? '')),
            'move.arrive' => $this->arrive($holder),
            'move.keys' => $this->keys($holder),
            'move.names' => $this->names($holder),
            'move.live' => $this->live($holder),
        };
    }

    private static function state(bool $done, string $words, ?string $page): array
    {
        return ['status' => 'read', 'done' => $done, 'words' => $words, 'page' => $page];
    }

    private function pack(FlowHolder $holder, string $siteId): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: the sample site is in a file now. No file was made.')];
        }
        try {
            $this->moves->startOut($holder->user, $this->sites->site($holder->user, $siteId), false);
        } catch (SiteRefused $e) {
            return ['status' => 'refused', 'reason' => $e->getMessage()];
        }

        return ['status' => 'accepted', 'words' => __('The box makes the file now. A large site takes some minutes.')];
    }

    private function file(FlowHolder $holder, string $siteId): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the file of the sample site is ready.'), null);
        }
        $move = array_values(array_filter($this->moves->mine($holder->user, $siteId), fn ($m) => $m['direction'] === 'out'))[0] ?? null;
        $page = '/settings/sites/'.rawurlencode($siteId).'#sit-move';

        return match (true) {
            $move === null => self::state(false, __('There is no file of this site yet. Go back and make it.'), null),
            $move['file'] => self::state(true, __('The file is ready. Download it on the page of the site.'), $page),
            $move['state'] === 'failed' => self::state(false, $move['message'], $page),
            default => self::state(false, trans_choice('{1} The box makes the file: :done of :total part is done.|[2,*] The box makes the file: :done of :total parts are done.', (int) $move['total'], ['done' => $move['done'], 'total' => $move['total']]), $page),
        };
    }

    /** The newest site this person brought to this box, or null. */
    private function newest(FlowHolder $holder): ?array
    {
        return $this->moves->mine($holder->user)[0] ?? null;
    }

    private function arrive(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the sample site is here as a draft.'), null);
        }
        $m = $this->newest($holder);

        return match (true) {
            $m === null => self::state(false, __('No site came to this box yet. Under the owner of the site choose "Bring in a site from another box".'), '/settings/sites'),
            $m['state'] === 'done' => self::state(true, __('The site ":title" is here as a draft.', ['title' => $m['title']]), '/settings/sites'),
            $m['state'] === 'failed' => self::state(false, $m['message'], '/settings/sites'),
            $m['state'] === 'uploading' => self::state(false, __('The file is not here whole yet. Choose the same file again. It goes on from the same place.'), '/settings/sites'),
            default => self::state(false, __('The box makes the site from the file now.'), '/settings/sites'),
        };
    }

    private function keys(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the sample site used one payment account. It is connected again.'), null);
        }
        $m = $this->newest($holder);
        if (($m['state'] ?? '') !== 'done') {
            return self::state(false, __('First bring the site in.'), '/settings/sites');
        }
        $names = array_values(array_unique(array_filter(array_map(fn ($k) => match ($k['code']) {
            'analytics' => __('visitor figures'),
            'search' => __('search figures'),
            'edge' => __('Cloudflare'),
            'payment' => __('payment account :name', ['name' => $k['name']]),
            default => null,
        }, $m['report']['left']['keys'] ?? []))));

        return $names === [] ? self::state(true, __('This site used no service with a key.'), null)
            : self::state(false, __('The old box used: :names. The report on the page has a button for each one.', ['names' => ReaderLanguage::list($names)]), '/settings/sites');
    }

    private function names(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the domain name of the sample site opens on this box.'), null);
        }
        $m = $this->newest($holder);
        if (($m['state'] ?? '') !== 'done') {
            return self::state(false, __('First bring the site in.'), '/settings/sites');
        }
        $page = '/settings/sites/'.$m['site_id'].'#sit-hosts';
        $wait = DB::table('site_hosts')->where('site_id', $m['site_id'])->where('state', '!=', 'verified')->orderBy('host')->limit(10)->pluck('host')->all();

        return match (true) {
            $wait !== [] => self::state(false, __('These names wait for their check: :names. The page shows the records to set.', ['names' => ReaderLanguage::list($wait)]), $page),
            DB::table('site_hosts')->where('site_id', $m['site_id'])->exists() => self::state(true, __('Every domain name of the site opens on this box.'), $page),
            default => self::state(true, __('The site has no domain name of its own.'), $page),
        };
    }

    private function live(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the sample site is public on this box.'), null);
        }
        $m = $this->newest($holder);
        if (($m['state'] ?? '') !== 'done') {
            return self::state(false, __('First bring the site in.'), '/settings/sites');
        }
        $on = DB::table('sites')->where('id', $m['site_id'])->whereNotNull('published_at')->exists();

        return self::state($on, $on ? __('The site is public on this box. Now take it down on the old box.') : __('The site is still a draft. Look at it, then press Publish.'), '/settings/sites/'.$m['site_id'].'#sit-publish');
    }
}
