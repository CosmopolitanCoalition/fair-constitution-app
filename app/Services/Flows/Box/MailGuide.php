<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Node\BundlePrograms;
use App\Services\NodeMail\MailPath;
use App\Services\NodeMail\MailPortTest;
use App\Services\NodeMail\MailPublish;
use App\Services\NodeMail\MailRecords;
use App\Services\NodeMail\MailWay;
use App\Services\NodeMail\NodeMailDomains;
use App\Services\NodeMail\NodeMailKeys;
use App\Services\NodeMail\NodeMailSettings;

/**
 * W-0501: the services of the own-mail guide (resources/flows/own-mail.json). Each act is the act of the
 * page Mail on this box, with the owner right (BoxOwner).
 *
 *   mail.state    (read) the switch, the line, the way of the mail, the names
 *   mail.on       switches the mail server on, makes the signing key of each mail name that has none,
 *                 writes its record where this box may, and asks the box to start the mail server
 *   mail.test     tests port 25 out and in
 *   mail.boxes    (read) the linked boxes
 *   mail.ask      asks a linked box to carry the mail of this one
 *   mail.offer    permits a linked box to send its mail through this one
 *   mail.service  saves the hosts of a relay service
 *   mail.records  (read) the DNS records, to copy
 *   mail.publish  writes the DNS records where this box may
 *
 * Practice: nothing is asked over the network, no key is made and no file is written. The acts answer with
 * a sample answer.
 */
final class MailGuide
{
    /** The most records one step shows. The page Mail on this box shows all. */
    private const MAX_RECORDS = 12;

    public function __construct(private readonly NodeMailSettings $settings, private readonly NodeMailDomains $domains, private readonly MailWay $way, private readonly MailPath $path) {}

    public function run(string $id, FlowHolder $holder, array $p): array
    {
        $owner = BoxOwner::is($holder);
        if ($id === 'mail.state') {
            return $this->state($owner);
        }
        if (! $owner) {
            return in_array($id, ['mail.boxes', 'mail.records'], true)
                ? ['status' => 'read', 'items' => [], 'records' => [], 'lines' => [['key' => 'om_owner_only']]]
                : ['status' => 'refused', 'reason' => __('Only the owner of this box changes its mail.')];
        }
        $practice = Rehearsal::open();
        if (! $practice && ! in_array($id, ['mail.boxes', 'mail.records'], true) && ! $this->way->ready()) {
            return ['status' => 'refused', 'reason' => __('This box needs its database update first.')];
        }
        $by = (string) $holder->userId();

        return match ($id) {
            'mail.on' => $practice ? self::done(__('Practice: the sample mail server is on. Nothing was started.')) : $this->on($holder),
            'mail.test' => self::done(implode(' ', MailPortTest::words($practice ? ['out' => 'closed', 'in' => 'closed', 'seen' => '192.0.2.10'] : app(MailPortTest::class)->run($by)))),
            'mail.boxes' => $this->boxes($practice),
            'mail.ask' => $this->told($practice ? null : $this->path->ask($by, (string) ($p['box'] ?? ''), (string) ($p['way'] ?? ''), (string) ($p['host'] ?? '')),
                __('The other box carries the mail of this box now.')),
            'mail.offer' => $this->told($practice ? null : $this->path->offer($by, (string) ($p['box'] ?? '')),
                __('That box may send its mail through this box now. Its owner asks for it in the same guide there.')),
            'mail.service' => $this->told($practice ? null : $this->way->saveService($by, preg_split('/[\s,;]+/', (string) ($p['mx'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [], (string) ($p['spf'] ?? '')),
                __('The relay service is saved. The records name it now.')),
            'mail.records' => $this->records($practice),
            'mail.publish' => $this->publish($practice),
        };
    }

    private static function done(string $words): array
    {
        return ['status' => 'accepted', 'words' => $words];
    }

    private function told(?string $problem, string $words): array
    {
        return $problem === null ? self::done($words) : ['status' => 'refused', 'reason' => $problem];
    }

    private function state(bool $owner): array
    {
        $lines = $owner ? [] : [['key' => 'om_owner_only']];
        $lines[] = ['key' => $this->settings->enabled() ? 'om_server_on' : 'om_server_off'];
        if ($owner) {
            $name = $this->domains->origin() ?? ($this->domains->all()[0] ?? null);
            $lines[] = $name === null ? ['key' => 'om_name_none'] : ['key' => 'om_name', 'args' => ['name' => $name]];
            $last = $this->way->ready() ? app(MailPortTest::class)->last() : null;
            $lines[] = ['key' => $last === null ? 'om_line_untested' : 'om_line_'.MailPortTest::advice($last)];
            $lines[] = ['key' => 'om_by_'.$this->way->kind(), 'args' => ['name' => (string) ($this->way->carrier()->peer_name ?? '')]];
        }

        return ['status' => 'read', 'may_act' => $owner, 'offer_practice' => ! $owner, 'lines' => $lines];
    }

    private function on(FlowHolder $holder): array
    {
        $names = $this->domains->all();
        if ($names === []) {
            return ['status' => 'refused', 'reason' => __('This box has no mail name yet. Give the box a name first.')];
        }
        $this->settings->save((string) $holder->userId(), ['enabled' => true]);
        $keys = app(NodeMailKeys::class);
        $made = false;
        foreach (array_slice($names, 0, 20) as $name) {
            if ($keys->row($name) === null && $keys->mayManage($holder->user, $name)) {
                $made = $keys->make($holder->user, $name) === null || $made;
            }
        }
        if ($made) {
            app(MailPublish::class)->all('dkim');
        }
        $said = app(BundlePrograms::class)->request('mail_server', 'start', (string) $holder->userId());

        return $said === null ? self::done(__('The mail server is on. The box starts it now. The first start can take some minutes.')) : ['status' => 'refused', 'reason' => $said];
    }

    private function boxes(bool $practice): array
    {
        $items = array_map(fn ($b) => ['id' => $b['id'], 'name' => $b['name'],
            'line' => ['key' => $b['tunnel'] ? 'om_box_tunnel' : 'om_box_item', 'args' => ['name' => $b['name']]]],
            array_slice($practice ? [['id' => CertificateGuide::SAMPLE_BOX, 'name' => __('Sample box'), 'tunnel' => true]] : $this->path->boxes(), 0, 20));

        return ['status' => 'read', 'items' => $items, 'lines' => $items === [] ? [['key' => 'om_boxes_none']] : []];
    }

    private function records(bool $practice): array
    {
        $records = [];
        $may = false;
        foreach ($practice ? ['sample-domain.example'] : $this->domains->all() as $domain) {
            foreach (app(MailRecords::class)->records($domain) as $r) {
                if (count($records) < self::MAX_RECORDS) {
                    $records[] = ['about' => 'mail_'.$r['about'], 'type' => $r['type'], 'host' => $r['host'], 'value' => $r['value']];
                }
            }
            $may = $may || $practice || app(MailPublish::class)->can($domain);
        }

        return ['status' => 'read', 'records' => $records, 'lines' => [['key' => match (true) {
            $records === [] => 'om_name_none',
            $may => 'om_records_box',
            default => 'om_records_self',
        }]], 'links' => [['key' => 'om_open_mail', 'href' => '/settings/mail']]];
    }

    private function publish(bool $practice): array
    {
        if ($practice) {
            return self::done(__('Practice: the records are in place. Nothing was written.'));
        }
        $r = app(MailPublish::class)->all();

        return $r['ok'] ? self::done($r['message']) : ['status' => 'refused', 'reason' => $r['message']];
    }
}
