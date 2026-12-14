<?php

namespace App\Services\NodeMail;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane node-mail (W-0501): the switch and the limits of the node's own mail server.
 *
 * One row in node_mail_settings. A limit the operator left empty uses the default in
 * config/nodemail.php. This class is the only reader and writer of the row.
 */
class NodeMailSettings
{
    /** The limits the operator can change, with the smallest and largest value each may take. */
    public const LIMITS = [
        'max_message_kb' => [64, 1048576],
        'max_attachment_kb' => [16, 1048576],
        'inbound_per_sender_hour' => [1, 100000],
        'outbound_per_person_hour' => [1, 100000],
        'reset_per_address_hour' => [1, 100],
        'reset_per_sender_hour' => [1, 1000],
        'reset_link_minutes' => [5, 1440],
    ];

    private ?bool $ready = null;

    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('node_mail_settings');
    }

    public function row(): ?object
    {
        return $this->ready() ? DB::table('node_mail_settings')->orderBy('created_at')->first() : null;
    }

    /** Is the node's own mail server switched on? */
    public function enabled(): bool
    {
        return (bool) ($this->row()->enabled ?? false);
    }

    /** One limit: the saved value, or the default from the configuration. */
    public function limit(string $key): int
    {
        [$min, $max] = self::LIMITS[$key];
        $saved = $this->row()->{$key} ?? null;
        $value = $saved !== null ? (int) $saved : (int) config('nodemail.'.$key, $min);

        return max($min, min($max, $value));
    }

    /** The name in the DNS record of the signing key. */
    public function selector(): string
    {
        $saved = (string) ($this->row()->dkim_selector ?? '');
        $label = \App\Support\AddressText::label($saved !== '' ? $saved : (string) config('nodemail.dkim_selector', 'cga1'));

        return $label ?? 'cga1';
    }

    /**
     * Every value for the page.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $out = ['enabled' => $this->enabled(), 'selector' => $this->selector()];
        foreach (array_keys(self::LIMITS) as $key) {
            $out[$key] = $this->limit($key);
        }

        return $out;
    }

    /**
     * Saves the switch and the limits that are given. An empty limit goes back to the default.
     *
     * @param  array<string, mixed>  $d
     */
    public function save(string $userId, array $d): void
    {
        if (! $this->ready()) {
            return;
        }
        $values = ['updated_by' => $userId, 'updated_at' => now()];
        if (array_key_exists('enabled', $d)) {
            $values['enabled'] = (bool) $d['enabled'];
        }
        foreach (self::LIMITS as $key => [$min, $max]) {
            if (! array_key_exists($key, $d)) {
                continue;
            }
            $values[$key] = $d[$key] === null || $d[$key] === '' ? null : max($min, min($max, (int) $d[$key]));
        }
        $row = $this->row();
        if ($row) {
            DB::table('node_mail_settings')->where('id', $row->id)->update($values);
        } else {
            DB::table('node_mail_settings')->insert($values + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        }
    }
}
