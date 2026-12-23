<?php

namespace App\Services\Replication;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-1093 (operator ruling 2026-12-20, rubric mesh-copy-holder-can-read): the two choices
 * about a copy of private data on another box.
 *
 * THE OWNER chooses for each copy: closed (sealed: the box that keeps it has no key and cannot
 * open it) or open (that box gets the key of the copy, sealed to its own node key, and could
 * open it). A new copy is closed.
 *
 * THE BOX THAT KEEPS COPIES states what it accepts from other boxes: closed copies, open copies,
 * both, or neither. With neither it keeps public records only. A box that never chose accepts
 * closed copies and no open copies. Only the operator of the box changes this.
 *
 * Before a part is sent, the owner's box asks the other box with the choice of the copy. A copy
 * the other box does not accept is not sent. The owner's page shows why on the copy, the other
 * box keeps the refusal with its reason, and both show it on the link between the two boxes.
 *
 * Public records of a community are not part of this: they copy to every linked box, open
 * (MeshCopy).
 */
class CopyTerms
{
    public const MODES = ['sealed', 'open'];

    /** True when this box has the columns and tables. Only a found answer is remembered. */
    public static function ready(): bool
    {
        $binding = 'copy-terms.ready.'.DB::getDefaultConnection();
        if (app()->bound($binding)) {
            return true;
        }
        try {
            $found = Schema::hasTable('replication_accept') && Schema::hasTable('replication_refusals')
                && Schema::hasColumn('replication_copies', 'sealing') && Schema::hasColumn('replication_holdings', 'sealing');
        } catch (\Throwable) {
            return false;
        }
        if ($found) {
            app()->instance($binding, true);
        }

        return $found;
    }

    /** @return array{sealed: bool, open: bool} what this box accepts from other boxes */
    public function accepts(): array
    {
        $row = self::ready() ? DB::table('replication_accept')->orderBy('created_at')->first() : null;

        return ['sealed' => $row === null ? true : (bool) $row->accepts_sealed, 'open' => $row === null ? false : (bool) $row->accepts_open];
    }

    public function acceptsMode(string $mode): bool
    {
        return in_array($mode, self::MODES, true) && $this->accepts()[$mode];
    }

    /** The choice of this box as it travels: sealed,open | sealed | open | none. */
    public function word(): string
    {
        $a = $this->accepts();

        return implode(',', array_keys(array_filter($a))) ?: 'none';
    }

    /** A received word, cleaned. Null when it is not one of the four. */
    public static function clean(mixed $word): ?string
    {
        return is_string($word) && in_array($word, ['sealed,open', 'sealed', 'open', 'none'], true) ? $word : null;
    }

    /** The operator of this box states what it accepts. */
    public function setAccepts(User $by, bool $sealed, bool $open): ?string
    {
        if (! self::ready()) {
            return __('Copies are not ready on this box yet.');
        }
        if (! (bool) ($by->is_operator ?? false)) {
            return __('Only the operator of this box chooses what it keeps for other boxes.');
        }
        $row = DB::table('replication_accept')->orderBy('created_at')->first();
        $values = ['accepts_sealed' => $sealed, 'accepts_open' => $open, 'set_by_user_id' => (string) $by->id, 'updated_at' => now()];
        if ($row === null) {
            DB::table('replication_accept')->insert($values + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        } else {
            DB::table('replication_accept')->where('id', $row->id)->update($values);
        }

        return null;
    }

    /** The keeping box notes a copy it did not accept. One line per copy. */
    public function refuse(string $copy, object $link, string $serverId, ?string $serverName, string $mode): void
    {
        $values = ['link_id' => (string) $link->id, 'owner_server_id' => $serverId, 'owner_name' => $serverName !== null ? mb_substr($serverName, 0, 160) : null,
            'sealing' => $mode, 'updated_at' => now()];
        if (DB::table('replication_refusals')->where('copy_wire_id', $copy)->update($values) === 0) {
            try {
                DB::table('replication_refusals')->insert($values + ['id' => (string) Str::uuid(), 'copy_wire_id' => $copy, 'created_at' => now()]);
            } catch (\Throwable) {
                // The same refusal was noted a moment ago.
            }
        }
    }

    public function accepted(string $copy): void
    {
        DB::table('replication_refusals')->where('copy_wire_id', $copy)->delete();
    }

    /** The owner's sentence for a copy the other box does not accept, as the copy keeps it. The page makes its own from the words. */
    public static function whyNotSent(string $mode, ?string $accepts): string
    {
        $theirs = match ($accepts) {
            'sealed' => __('That box keeps only copies it cannot open.'),
            'open' => __('That box keeps only copies it could open.'),
            'none' => __('That box keeps public records only.'),
            default => __('That box does not accept this kind of copy.'),
        };

        return $theirs.' '.match ($mode) {
            'open' => __('This copy is open, so nothing was sent.'),
            'sealed' => __('This copy is closed, so nothing was sent.'),
            default => __('Nothing was sent.'),
        };
    }

    /**
     * The copies this box did not accept: who asked, how the copy came, and what this box accepts.
     * The page makes the sentence from these words.
     *
     * @return list<array<string, mixed>>
     */
    public function refusals(?array $linkIds = null): array
    {
        if (! self::ready()) {
            return [];
        }
        $word = $this->word();

        return DB::table('replication_refusals')->when($linkIds !== null, fn ($q) => $q->whereIn('link_id', $linkIds))
            ->orderByDesc('updated_at')->limit(100)->get()->map(fn ($r) => [
                'id' => (string) $r->id, 'link_id' => (string) $r->link_id, 'node' => $r->owner_name, 'sealing' => (string) $r->sealing,
                'accepts' => $word, 'at' => $r->updated_at,
            ])->values()->all();
    }

    /**
     * What the link list shows for each link: the copies this box sends over it with the owner's
     * choice and the other box's answer, what this box accepts on a link it keeps copies for, and
     * the copies it did not accept there. Three bounded reads for the whole list.
     *
     * @param  list<object>  $links  rows of peer_links
     * @return array<string, array<string, mixed>> link id => the facts
     */
    public function forLinks(array $links): array
    {
        if (! self::ready() || $links === []) {
            return [];
        }
        $ids = array_map(fn ($l) => (string) $l->id, $links);
        $out = [];
        $accepts = $this->accepts();
        foreach ($links as $l) {
            $storage = in_array('storage', (array) (is_string($l->scopes) ? json_decode($l->scopes, true) : $l->scopes), true);
            $out[(string) $l->id] = ['copies' => [], 'refused' => [], 'accepts' => $storage && $l->direction === 'incoming' ? $accepts : null];
        }
        foreach (DB::table('replication_copies')->whereIn('link_id', $ids)->where('status', 'active')->limit(500)->get(['link_id', 'store', 'sealing', 'holder_accepts', 'last_error']) as $c) {
            $mode = (string) $c->sealing;
            $accepted = $c->holder_accepts === null ? null : ($c->holder_accepts !== 'none' && in_array($mode, explode(',', (string) $c->holder_accepts), true));
            $out[(string) $c->link_id]['copies'][] = ['store' => (string) $c->store, 'sealing' => $mode, 'holder_accepts' => $c->holder_accepts,
                'accepted' => $accepted];
        }
        foreach ($this->refusals($ids) as $r) {
            $out[$r['link_id']]['refused'][] = $r;
        }

        return $out;
    }
}
