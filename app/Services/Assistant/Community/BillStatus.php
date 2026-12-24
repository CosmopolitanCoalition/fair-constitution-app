<?php

namespace App\Services\Assistant\Community;

use App\Models\Bill;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-0599 - "what is the status of a bill".
 *
 * With a name it finds the bills of the person's own legislatures whose title holds the
 * words. With no name it lists the newest bills of those legislatures, in the order of the
 * bills page (newest first). The status is the one the bills page shows, in plain words.
 */
final class BillStatus
{
    /** The most bills one answer lists. */
    private const CAP = 6;

    /** Each bill status in plain words. */
    private const WORDS = [
        Bill::STATUS_INTRODUCED => 'introduced, not yet sent to a committee',
        Bill::STATUS_REFERRED => 'sent to a committee',
        Bill::STATUS_IN_COMMITTEE => 'in committee',
        Bill::STATUS_REPORTED => 'reported back by the committee',
        Bill::STATUS_TABLED => 'set aside',
        Bill::STATUS_ON_FLOOR => 'on the floor for a vote',
        Bill::STATUS_PASSED => 'passed',
        Bill::STATUS_FAILED => 'failed',
        Bill::STATUS_ENACTED => 'enacted, it is law now',
        Bill::STATUS_WITHDRAWN => 'withdrawn',
    ];

    public function __construct(private readonly PersonPlaces $places) {}

    /** The status of a bill in plain words. */
    public static function words(string $status): string
    {
        return isset(self::WORDS[$status]) ? __(self::WORDS[$status]) : \App\Support\CodeWords::of($status);
    }

    /** @return array{text: string, data: array<string, mixed>} */
    public function answer(string $userId, string $query = ''): array
    {
        $places = $this->places->of($userId);
        if ($places === []) {
            return PersonPlaces::missing('legislature');
        }
        $legislatures = $this->places->legislatures($places);
        if ($legislatures === []) {
            return ['text' => __('The places you live in have no active legislature yet, so there are no bills to show.'), 'data' => ['bills' => [], 'href' => null]];
        }
        $byId = [];
        foreach ($legislatures as $l) {
            $byId[$l['id']] = $l;
        }
        // The page of the most local legislature lists its bills.
        $listPage = '/legislatures/'.$legislatures[0]['id'].'/bills';

        $query = self::named($query);
        $rows = DB::table('bills')->whereIn('legislature_id', array_keys($byId))->whereNull('deleted_at')
            ->when($query !== '', fn ($q) => $q->whereRaw("lower(title) like ? escape '\\'", ['%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], mb_strtolower($query)).'%']))
            ->orderByDesc('introduced_at')->limit(self::CAP)
            ->get(['id', 'legislature_id', 'title', 'status', 'introduced_at']);
        if ($rows->isEmpty()) {
            return ['text' => ($query !== ''
                ? __('I found no bill named ":query" in your legislatures.', ['query' => $query])
                : __('Your legislatures have no bills yet.')).' '.__('Page: :list_page', ['list_page' => $listPage]), 'data' => ['bills' => [], 'href' => $listPage]];
        }

        $lines = [];
        $data = [];
        foreach ($rows as $b) {
            $href = '/bills/'.$b->id;
            $lines[] = '- '.__(':title (:place): :status. Page: :href', ['title' => Str::limit((string) $b->title, 90), 'place' => $byId[(string) $b->legislature_id]['place'], 'status' => self::words((string) $b->status), 'href' => $href]);
            $data[] = ['id' => (string) $b->id, 'title' => (string) $b->title, 'status' => (string) $b->status, 'legislature_id' => (string) $b->legislature_id, 'href' => $href];
        }

        return ['text' => ($query !== '' ? __('Bills that match ":query":', ['query' => $query]) : __('The newest bills in your legislatures:'))."\n".implode("\n", $lines)
            .($query === '' ? "\n".__('All bills: :page', ['page' => $listPage]) : ''), 'data' => ['bills' => $data, 'href' => $listPage]];
    }

    /** The name the person gave, without the small words around it. Empty when they named no bill. */
    public static function named(string $query): string
    {
        $query = trim(preg_replace('/\s+/', ' ', $query) ?? '');
        $query = trim((string) preg_replace('/^((of|for|on|about|the|a|an|bill|bills|named|called)\s+)+/i', '', $query.' '));
        if (in_array(mb_strtolower($query), ['', 'in my legislature', 'my legislature', 'my bills', 'all', 'status'], true)) {
            return '';
        }

        return mb_substr($query, 0, 120);
    }
}
