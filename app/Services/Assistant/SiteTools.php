<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\Sites\Move\SiteMoves;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\Sites;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-1037: the assistant tools of the websites a person edits.
 *
 *   sit_status  says which sites are public or a draft, and how far an import or a move is. Reads only.
 *   sit_move    makes the file that moves one site to another box, after the person approves the card.
 *               The private answers of the forms are never in a file made here: the person takes
 *               them only with the box ticked on the page of the site.
 */
class SiteTools
{
    public const STATUS = 'sit_status';

    public const MOVE = 'sit_move';

    public const TOOLS = [self::STATUS, self::MOVE];

    /** The most lines one answer says. */
    private const LINES = 8;

    public function __construct(private readonly Sites $sites, private readonly SiteMoves $moves) {}

    /**
     * The values the card shows: the full name of the site.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, string>
     */
    public function prepared(string $userId, string $toolId, array $args): array
    {
        $said = trim(is_string($args['site'] ?? null) ? $args['site'] : '') ?: trim(is_string($args['text'] ?? null) ? $args['text'] : '');
        if ($toolId === self::STATUS) {
            return [];
        }
        $rows = $this->rows($userId);
        $row = $this->pick($rows, $said) ?? (count($rows) === 1 ? $rows[0] : null);

        return ['site' => $row['title'] ?? (is_string($args['site'] ?? null) ? trim($args['site']) : '')];
    }

    /** @param  array<string, mixed>  $args */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
        if ($toolId !== self::MOVE) {
            return null;
        }
        $rows = $this->rows($userId);
        if ($rows === [] || ! SiteMoves::ready()) {
            return __('You have no site on this box.');
        }

        return $this->pick($rows, (string) ($args['site'] ?? '')) !== null ? null
            : __('Which site do you mean? You edit: :names.', ['names' => ReaderLanguage::list(array_slice(array_column($rows, 'title'), 0, self::LINES))]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args): array
    {
        return $toolId === self::MOVE ? $this->move($userId, $args) : $this->status($userId);
    }

    /** @param  array<string, mixed>  $args */
    private function move(string $userId, array $args): array
    {
        if (($no = $this->missing($userId, self::MOVE, $args)) !== null) {
            return ['text' => $no, 'data' => []];
        }
        $row = $this->pick($this->rows($userId), (string) $args['site']);
        $by = User::query()->findOrFail($userId);
        try {
            $id = $this->moves->startOut($by, $this->sites->site($by, $row['id']), false);
        } catch (SiteRefused $e) {
            return ['text' => $e->getMessage(), 'data' => []];
        }

        return ['text' => __('The box makes the file of ":title" now. When it is ready, download it on the page of the site, under "Move this site to another box".', ['title' => $row['title']]), 'data' => ['move_id' => $id, 'open' => '/settings/sites/'.$row['id'].'#sit-move']];
    }

    private function status(string $userId): array
    {
        $rows = $this->rows($userId);
        $lines = array_map(fn ($r) => $r['published'] ? __('":title" is public.', ['title' => $r['title']]) : __('":title" is a draft.', ['title' => $r['title']]), array_slice($rows, 0, self::LINES));
        $by = User::query()->find($userId);
        foreach ($by !== null ? $this->working($by) : [] as $line) {
            $lines[] = $line;
        }

        return ['text' => $lines === [] ? __('You have no site on this box.') : implode(' ', $lines), 'data' => ['sites' => $rows, 'open' => '/settings/sites']];
    }

    /**
     * The imports and moves of this person that are not finished, or finished in the last two days.
     *
     * @return list<string>
     */
    private function working(User $by): array
    {
        $out = [];
        $percent = fn (int $done, int $total) => $total > 0 ? min(99, intdiv($done * 100, $total)) : 0;
        if (Schema::hasTable('site_imports')) {
            foreach (DB::table('site_imports')->where('created_by', (string) $by->getKey())->where('updated_at', '>', now()->subDays(2))->orderByDesc('updated_at')->limit(self::LINES)
                ->get(['source_name', 'state', 'done_items', 'total_items', 'message']) as $i) {
                $out[] = match ((string) $i->state) {
                    'done' => __('The import of :name is done.', ['name' => $i->source_name]),
                    'failed' => __('The import of :name stopped: :why', ['name' => $i->source_name, 'why' => $i->message]),
                    'uploading' => __('The import of :name waits for its files.', ['name' => $i->source_name]),
                    default => __('The import of :name is at :percent percent.', ['name' => $i->source_name, 'percent' => $percent((int) $i->done_items, (int) $i->total_items)]),
                };
            }
        }
        $moves = SiteMoves::ready() ? DB::table('site_moves')->where('created_by', (string) $by->getKey())->where('updated_at', '>', now()->subDays(2))->orderByDesc('updated_at')->limit(self::LINES)->pluck('id') : [];
        foreach ($moves as $id) {
            $m = rescue(fn () => $this->moves->view($by, (string) $id), null, false);
            if ($m === null || $m['state'] === 'removed') {
                continue;
            }
            $name = $m['title'] !== '' ? $m['title'] : $m['owner']['label'];
            $out[] = match (true) {
                $m['state'] === 'done' && $m['direction'] === 'out' => __('The file that moves ":title" is ready to download.', ['title' => $name]),
                $m['state'] === 'done' => __('":title" came from another box and is here.', ['title' => $name]),
                $m['state'] === 'failed' => __('The move of ":title" stopped: :why', ['title' => $name, 'why' => $m['message']]),
                $m['state'] === 'uploading' => __('The file of a moved site for :title is not here whole yet.', ['title' => $name]),
                default => __('The move of ":title" is at :percent percent.', ['title' => $name, 'percent' => $m['direction'] === 'out' ? $percent($m['done'], $m['total']) : $percent($m['have'], $m['bytes'])]),
            };
        }

        return $out;
    }

    /** @return list<array{id: string, title: string, published: bool}> */
    private function rows(string $userId): array
    {
        $by = User::query()->find($userId);
        if ($by === null || ! $this->sites->ready()) {
            return [];
        }
        $out = [];
        foreach ($this->sites->mine($by) as $row) {
            if ($row['site'] !== null) {
                $out[] = ['id' => $row['site']['id'], 'title' => $row['site']['title'], 'published' => $row['site']['published']];
            }
        }

        return $out;
    }

    /** The one site whose name is these words, or whose name these words hold. Null when none or more than one fits. */
    private function pick(array $rows, string $said): ?array
    {
        $low = fn (string $s) => mb_strtolower(trim($s));
        $said = $low($said);
        if ($said === '') {
            return null;
        }
        $same = array_values(array_filter($rows, fn ($r) => $low($r['title']) === $said));
        $fit = $same !== [] ? $same : array_values(array_filter($rows, fn ($r) => $low($r['title']) !== '' && str_contains($said, $low($r['title']))));

        return count($fit) === 1 ? $fit[0] : null;
    }
}
