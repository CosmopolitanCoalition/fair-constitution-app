<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Dav\AppPasswords;
use App\Services\Node\ZoneData;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane dav-sync (W-0680): the settings page for calendar and contact sync with phone apps.
 *
 * The page shows the server address and the user name, the steps for an iPhone, an Android phone
 * with a sync app, and a desktop app, the two DNS records the owner of a domain may add, and the
 * person's app passwords. A new app password is shown once, in the answer that makes it.
 */
class DavSyncController extends Controller
{
    public function __construct(private readonly AppPasswords $passwords) {}

    public function show(Request $r)
    {
        return Inertia::render('Personal/DavSync', ['view' => $this->view($r)]);
    }

    public function store(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|max:60']);
        $made = $this->passwords->issue((string) $r->user()->id, $d['name']);
        abort_if(is_string($made), 422, is_string($made) ? $made : '');

        // The key is in this answer only. The node keeps its hash.
        return response()->json(['view' => $this->view($r), 'password' => $made['key'], 'id' => $made['id']], 201);
    }

    public function revoke(Request $r, string $id)
    {
        abort_unless($this->passwords->revoke((string) $r->user()->id, $id), 404);

        return response()->json(['view' => $this->view($r)]);
    }

    /** @return array<string, mixed> */
    private function view(Request $r): array
    {
        $host = $r->getHost();
        $port = (int) $r->getPort();
        $secure = $r->isSecure();
        $srvPort = $secure ? ($port ?: 443) : 443;
        $services = [];
        try {
            $services = app(ZoneData::class)->servicesOn();
        } catch (\Throwable) {
            $services = [];
        }

        return [
            'server' => $host,
            'address' => rtrim(url('/'), '/').'/dav/',
            'secure' => $secure,
            'user_name' => (string) ($r->user()->email ?? $r->user()->id),
            'well_known' => [url('/.well-known/caldav'), url('/.well-known/carddav')],
            // The records the owner of a domain may add so an app finds the node from the domain alone.
            // The node never writes these. On a zone this node serves, the zone page adds them.
            'records' => [
                ['name' => '_caldavs._tcp.'.$host.'.', 'type' => 'SRV', 'value' => '0 1 '.$srvPort.' '.$host.'.'],
                ['name' => '_caldavs._tcp.'.$host.'.', 'type' => 'TXT', 'value' => '"path=/dav/"'],
                ['name' => '_carddavs._tcp.'.$host.'.', 'type' => 'SRV', 'value' => '0 1 '.$srvPort.' '.$host.'.'],
                ['name' => '_carddavs._tcp.'.$host.'.', 'type' => 'TXT', 'value' => '"path=/dav/"'],
            ],
            'zone' => ['calendar' => in_array('calendar', $services, true), 'contacts' => in_array('contacts', $services, true)],
            'passwords' => $this->passwords->live((string) $r->user()->id),
        ];
    }
}
