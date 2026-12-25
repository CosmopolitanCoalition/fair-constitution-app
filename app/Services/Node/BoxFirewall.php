<?php

namespace App\Services\Node;

use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1112 - the firewall of this box, as the owner chooses it.
 *
 * The app never touches the firewall. It writes the choice to plan.json in the folder config('exposed.dir').
 * The helper on the host (scripts/ops/box_firewall.py, the service cga-box-firewall) reads it, sets the
 * rules, and writes what it sees and does to seen.json. This class owns both files on the side of the app.
 *
 * A box starts by watching: nothing is blocked. close() asks the helper to block every port that is not on
 * the list (ExposedServices). The helper opens the box again after two minutes unless the owner says keep().
 * The helper holds that clock, so it also runs when the owner cannot reach the page any more. A choice that
 * was not kept is taken back here too, so the page shows the rules that hold.
 */
class BoxFirewall
{
    public const TABLE = 'node_firewall';

    /** A helper that wrote nothing for this long does not run. It writes each minute, except during a trial. */
    public const SILENT_AFTER = 200;

    public const TRIAL_SECONDS = 120;

    public function ready(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * What the page, the guide and the assistant show.
     *
     * helper   none (never seen), silent (it stopped), no_tool (nft is missing) or on
     * phase    watch, trial, closed or none: what the rules do now
     * asked    a choice waits for the helper
     * left     seconds until the box opens again, during a trial
     * said     not_kept, refused, ask_again or opened_at_box: what the helper did with the last choice
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $seen = $this->seen();
        $row = $this->sync($seen);
        $listeners = $seen['listeners'] ?? null;
        $helper = match (true) {
            $seen === null => 'none',
            now()->getTimestamp() - $seen['at'] > self::SILENT_AFTER => 'silent',
            ! $seen['tool'] => 'no_tool',
            default => 'on',
        };

        return ExposedServices::compare($row['reaches'], $listeners, $seen['tried'] ?? []) + [
            'ready' => $this->ready(), 'helper' => $helper, 'seen_at' => $seen === null ? null : now()->setTimestamp($seen['at'])->toIso8601String(),
            'phase' => $seen['phase'] ?? 'none',
            'asked' => $helper === 'on' && $row['revision'] !== null && $seen['revision'] !== $row['revision'] && $seen['returned'] !== $row['revision'],
            'left' => ($seen['phase'] ?? '') === 'trial' && $seen['until'] !== null ? max(0, $seen['until'] - now()->getTimestamp()) : null,
            'kept' => $row['kept'] !== null && $row['kept'] === $row['revision'],
            'said' => $seen['said'] ?? '',
        ];
    }

    /** Asks the helper to block what is not on the list. Returns a sentence when that cannot be, else null. */
    public function close(?string $userId): ?string
    {
        $s = $this->state();
        if (($no = $this->missing($s)) !== null) {
            return $no;
        }
        if ($s['phase'] === 'trial') {
            return __('The box is closed for two minutes now. Say if you keep it.');
        }
        if ($s['phase'] === 'closed' && ! $s['asked']) {
            return __('The box is closed already.');
        }

        return $this->choose($userId, ['mode' => 'closed']);
    }

    /** The owner keeps the rules of the trial. */
    public function keep(?string $userId): ?string
    {
        $seen = $this->seen();
        $row = $this->sync($seen);
        if ($row['before'] !== null && $row['kept'] === null && $seen !== null && $seen['revision'] !== $row['revision']) {
            return __('The box is not closed yet. Wait some seconds, then keep it.');
        }
        if ($seen === null || $seen['phase'] !== 'trial' || $seen['revision'] !== $row['revision'] || ($seen['until'] ?? 0) <= now()->getTimestamp()) {
            return __('There is nothing to keep now. Close the box first, then keep it in the two minutes after.');
        }
        DB::table(self::TABLE)->update(['kept' => $row['revision'], 'set_by' => $userId, 'updated_at' => now()]);

        return $this->writePlan();
    }

    /** Back to watching. It needs no word after it, and nothing refuses it. */
    public function open(?string $userId): ?string
    {
        if (! $this->ready()) {
            return __('This box needs a database update before that can be saved.');
        }

        return $this->choose($userId, ['mode' => 'watch'], false);
    }

    /** From where one service may be reached. On a closed box this is a new choice with its own two minutes. */
    public function reach(?string $userId, string $service, string $reach): ?string
    {
        if (ExposedServices::find($service) === null || ! in_array($reach, ExposedServices::choices($service), true)) {
            return __('That choice does not exist.');
        }
        if (! $this->ready()) {
            return __('This box needs a database update before that can be saved.');
        }
        $row = $this->sync($this->seen());
        if (ExposedServices::reach($service, $row['reaches']) === $reach) {
            return null;
        }
        $reaches = [$service => $reach] + $row['reaches'];
        if ($row['mode'] !== 'closed') {
            $this->store($userId, ['reaches' => json_encode($reaches)]);

            return $this->writePlan();
        }
        if (($no = $this->missing($this->state())) !== null) {
            return $no;
        }

        return $this->choose($userId, ['mode' => 'closed', 'reaches' => json_encode($reaches)]);
    }

    /** Writes the list for the helper. Returns a sentence when the file cannot be written, else null. */
    public function writePlan(): ?string
    {
        $row = $this->row();
        $dir = (string) config('exposed.dir');
        $text = (string) json_encode([
            'version' => 1, 'mode' => $row['mode'], 'revision' => $row['revision'] ?? 'start', 'kept' => $row['kept'],
            'allow' => ExposedServices::allow($row['reaches'], $this->seen()['listeners'] ?? []),
        ], JSON_PRETTY_PRINT);
        $new = $dir.'/.plan.'.Str::random(12);
        if ((! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) || @file_put_contents($new, $text) === false || ! @rename($new, $dir.'/plan.json')) {
            @unlink($new);

            return __('This box cannot write the list for the firewall helper.');
        }

        return null;
    }

    /** Where the box stands, in plain sentences, for the guide and the assistant. */
    public function words(?array $s = null): string
    {
        $s ??= $this->state();
        $lines = [match (true) {
            $s['helper'] === 'none' => __('The firewall helper does not run on this box, so I do not know which ports are open.'),
            $s['helper'] === 'silent' => __('The firewall helper is silent. This is what it saw last.'),
            $s['helper'] === 'no_tool' => __('The firewall tool nftables is missing on this box, so it cannot be closed.'),
            $s['asked'] => __('Your choice waits for the firewall helper. That takes some seconds.'),
            $s['phase'] === 'trial' => trans_choice('{1} The box is closed. It opens again in :n second unless you keep it.|[2,*] The box is closed. It opens again in :n seconds unless you keep it.', (int) $s['left'], ['n' => (int) $s['left']]),
            $s['phase'] === 'closed' => __('The box is closed. Only the services on the list answer.'),
            default => __('The firewall only watches now. Nothing is blocked.'),
        }];
        if ($s['helper'] !== 'none') {
            $open = array_values(array_filter($s['services'], fn ($x) => $x['seen'] === 'open' && ! $x['inside'] && $x['reach'] !== 'box'));
            $lines[] = $open === [] ? __('No service of the list answers now.')
                : __('Open now: :list.', ['list' => ReaderLanguage::list(array_map(fn ($x) => $x['name'].' ('.self::reachWords($x['reach']).')', $open))]);
            $odd = array_map(fn ($x) => __(':port, by :who', ['port' => $x['port'], 'who' => $x['who'] ?? __('an unknown program')]), $s['unlisted']);
            $lines[] = $odd === [] ? __('No other port is open.') : __('Not on the list: :list.', ['list' => implode('; ', array_slice($odd, 0, 8))]);
        }

        return implode(' ', $lines);
    }

    public static function reachWords(string $reach): string
    {
        return match ($reach) {
            'box' => __('this box only'),
            'home' => __('at home'),
            'mesh' => __('at home and from linked boxes'),
            default => __('from everywhere'),
        };
    }

    /** What stands in the way of closing the box, or null. */
    private function missing(array $s): ?string
    {
        return match (true) {
            ! $s['ready'] => __('This box needs a database update before that can be saved.'),
            $s['helper'] === 'none' => __('The firewall helper does not run on this box yet. Run ./get-started.sh on the box and answer yes to the firewall helper.'),
            $s['helper'] === 'silent' => __('The firewall helper does not answer. Start it again on the box: sudo systemctl restart cga-box-firewall'),
            $s['helper'] === 'no_tool' => __('The firewall tool is missing. Install the package nftables on the box first.'),
            default => null,
        };
    }

    /** A new choice. With $before the choice that holds now comes back when the owner does not keep the new one. */
    private function choose(?string $userId, array $new, bool $before = true): ?string
    {
        $row = $this->sync($this->seen());
        // A choice on top of one that is not kept yet falls back to the last kept one, not to that one.
        $back = $row['before'] ?? ['mode' => $row['mode'], 'revision' => $row['revision'] ?? 'start', 'kept' => $row['kept'], 'reaches' => $row['reaches']];
        $this->store($userId, $new + ['revision' => (string) Str::uuid(), 'kept' => null, 'before' => $before ? json_encode($back) : null]);

        return $this->writePlan();
    }

    /** Brings the row in line with what the helper did: a choice it took back, or one that holds now. */
    private function sync(?array $seen): array
    {
        $row = $this->row();
        if ($seen === null) {
            return $row;
        }
        if ($row['before'] === null) {
            // The box was opened by hand, or it asks again on a new system disk. The kept choice does not hold there.
            return $seen['returned'] !== null && $seen['returned'] === $row['revision'] ? ['mode' => 'watch', 'revision' => $row['revision'], 'kept' => null] + $row : $row;
        }
        if ($seen['returned'] === $row['revision']) {
            $b = $row['before'];
            $this->store(null, ['mode' => $b['mode'], 'revision' => $b['revision'], 'kept' => $b['kept'], 'reaches' => json_encode((object) $b['reaches']), 'before' => null], false);
            $this->writePlan();

            return $this->row();
        }
        if ($seen['phase'] === 'closed' && $seen['revision'] === $row['revision']) {
            $this->store(null, ['before' => null], false);
        }

        return $row;
    }

    /** @return array{mode: string, revision: ?string, kept: ?string, reaches: array<string, string>, before: ?array<string, mixed>} */
    private function row(): array
    {
        $r = $this->ready() ? DB::table(self::TABLE)->orderBy('created_at')->first() : null;
        $before = json_decode((string) ($r->before ?? ''), true);

        return ['mode' => $r->mode ?? 'watch', 'revision' => $r->revision ?? null, 'kept' => $r->kept ?? null,
            'reaches' => (array) (json_decode((string) ($r->reaches ?? ''), true) ?: []), 'before' => is_array($before) ? $before : null];
    }

    private function store(?string $userId, array $values, bool $signed = true): void
    {
        $values += ['updated_at' => now()] + ($signed ? ['set_by' => $userId] : []);
        if (DB::table(self::TABLE)->update($values) === 0) {
            DB::table(self::TABLE)->insert($values + ['id' => (string) Str::uuid(), 'mode' => 'watch', 'revision' => (string) Str::uuid(), 'created_at' => now()]);
        }
    }

    /**
     * The file of the helper, with values of a known shape only. Null when there is none.
     *
     * @return array<string, mixed>|null
     */
    private function seen(): ?array
    {
        $file = config('exposed.dir').'/seen.json';
        clearstatcache(true, $file);
        $raw = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (! is_array($raw) || ! is_int($raw['at'] ?? null)) {
            return null;
        }
        $port = fn ($x) => is_array($x) && in_array($x['proto'] ?? null, ['tcp', 'udp'], true) && is_int($x['port'] ?? null) && $x['port'] >= 1 && $x['port'] <= 65535;
        $word = fn ($x) => is_string($x) && $x !== '' ? mb_substr($x, 0, 60) : null;
        $listeners = is_array($raw['listeners'] ?? null) ? array_values(array_map(fn ($l) => [
            'proto' => $l['proto'], 'port' => $l['port'], 'bind' => in_array($l['bind'] ?? null, ['box', 'mesh', 'net'], true) ? $l['bind'] : 'net',
            'program' => $word($l['program'] ?? null), 'service' => $word($l['service'] ?? null), 'short' => ($l['short'] ?? false) === true,
        ], array_filter($raw['listeners'], $port))) : null;

        return [
            'at' => $raw['at'], 'tool' => ($raw['tool'] ?? false) === true, 'listeners' => $listeners,
            'phase' => in_array($raw['phase'] ?? null, ['watch', 'trial', 'closed'], true) ? $raw['phase'] : 'none',
            'revision' => $word($raw['revision'] ?? null), 'returned' => $word($raw['returned'] ?? null), 'until' => is_int($raw['until'] ?? null) ? $raw['until'] : null,
            'said' => in_array($raw['said'] ?? null, ['not_kept', 'refused', 'ask_again', 'opened_at_box'], true) ? $raw['said'] : '',
            'tried' => array_values(array_filter((array) ($raw['tried'] ?? []), fn ($x) => $port($x) && in_array($x['from'] ?? null, ['home', 'outside'], true))),
        ];
    }
}
