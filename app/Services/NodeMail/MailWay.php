<?php

namespace App\Services\NodeMail;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0501: which server takes the mail of this box from the world, as the DNS records say it.
 *
 *   own      this box, on port 25
 *   box      a linked box that carries the mail (MailPath)
 *   service  a relay service the owner chose
 *
 * MailRecords and ZoneData read the MX and SPF values here, so the page and the zone say the same.
 */
class MailWay
{
    public function __construct(private readonly NodeMailSettings $settings) {}

    public function ready(): bool
    {
        return $this->settings->ready() && Schema::hasTable('node_mail_paths');
    }

    /** The row of the box that carries the mail of this one, or null. */
    public function carrier(): ?object
    {
        return $this->ready() ? DB::table('node_mail_paths')->where('role', 'client')->where('status', 'active')->first() : null;
    }

    public function kind(): string
    {
        return $this->carrier() !== null ? 'box' : ($this->serviceHosts() !== [] ? 'service' : 'own');
    }

    /** @return list<string> the mail hosts of the relay service, in order */
    public function serviceHosts(): array
    {
        $kept = json_decode((string) ($this->settings->row()->service_mx ?? ''), true);

        return is_array($kept) ? array_values(array_filter($kept, 'is_string')) : [];
    }

    /** The name the relay service gives for the sender rule (SPF include), or null. */
    public function serviceSpf(): ?string
    {
        $v = (string) ($this->settings->row()->service_spf ?? '');

        return $v === '' ? null : $v;
    }

    /** @return list<string>|null the hosts the MX records name, or null when it is this box itself */
    public function mxHosts(): ?array
    {
        $carrier = $this->carrier();
        if ($carrier !== null) {
            return [(string) $carrier->peer_mail_host];
        }

        return $this->serviceHosts() ?: null;
    }

    /** The SPF rule: the servers the MX records name, and the relay service when one sends. */
    public function spf(): string
    {
        $include = $this->serviceSpf();

        return 'v=spf1 mx'.($include === null ? '' : ' include:'.$include).' -all';
    }

    /**
     * Saves the relay service: the hosts its page names for incoming mail, and its name for the sender rule.
     * Returns a sentence when refused.
     *
     * @param  list<string>  $hosts
     */
    public function saveService(string $userId, array $hosts, string $spf): ?string
    {
        if (! $this->ready()) {
            return __('This box needs its database update first.');
        }
        $name = fn (string $v): bool => strlen($v) <= 253 && preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D', $v) === 1;
        $clean = [];
        foreach ($hosts as $h) {
            $h = strtolower(trim($h, " \t\r\n."));
            if ($h === '') {
                continue;
            }
            if (! $name($h) || count($clean) >= 5) {
                return __('Give at most five host names, for example mx1.example.net.');
            }
            $clean[] = $h;
        }
        $spf = strtolower(trim($spf, " \t\r\n."));
        $spf = str_starts_with($spf, 'include:') ? substr($spf, 8) : $spf;
        if ($spf !== '' && ! $name($spf)) {
            return __('Give the sender name as a host name, for example spf.example.net.');
        }
        if ($clean !== [] && $this->carrier() !== null) {
            return __('Another box carries the mail of this box now. End that first.');
        }
        $this->settings->keep($userId, ['service_mx' => $clean === [] ? null : json_encode(array_values(array_unique($clean))), 'service_spf' => $spf === '' ? null : $spf]);

        return null;
    }
}
