<?php

namespace App\Services\Routines;

use Illuminate\Support\Facades\DB;

/**
 * W-0601 - a community read tool for the assistant and for routines.
 *
 * It reads the public record of laws, and only for the places where the person is a resident now.
 * Every read is bounded: the person's own residency rows by the person's id, then a few laws of
 * those places. Nothing is written.
 */
class CommunityReads
{
    /** How many places of one person are read. A residency covers a place and the places above it. */
    private const MAX_PLACES = 16;

    /** How many laws are named. */
    private const MAX_LAWS = 5;

    /**
     * The newest laws in force in the places where the person is a resident.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function newLaws(string $userId): array
    {
        $places = DB::table('residency_confirmations')->where('user_id', $userId)->where('is_active', true)
            ->limit(self::MAX_PLACES)->pluck('jurisdiction_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
        if ($places === []) {
            return ['text' => __('You are not a resident of a community on this box yet.'), 'data' => ['laws' => []]];
        }
        $rows = DB::table('laws')->whereIn('jurisdiction_id', $places)->where('status', 'in_force')->whereNull('deleted_at')
            ->orderByDesc('enacted_at')->limit(self::MAX_LAWS)->get(['id', 'jurisdiction_id', 'act_number', 'title', 'enacted_at']);
        if ($rows->isEmpty()) {
            return ['text' => __('No laws are in force where you live.'), 'data' => ['laws' => []]];
        }
        // The names of the places are read by their ids.
        $names = DB::table('jurisdictions')->whereIn('id', $rows->pluck('jurisdiction_id')->unique()->values()->all())->pluck('name', 'id');
        $lines = $rows->map(fn ($l) => '- '.$l->title.' ('.$l->act_number.', '.($names[$l->jurisdiction_id] ?? __('your community')).', '.\App\Support\SpokenTime::date(\Illuminate\Support\Carbon::parse((string) $l->enacted_at), 'j M Y').')');

        return ['text' => __("The newest laws where you live:\n:list", ['list' => $lines->implode("\n")]),
            'data' => ['laws' => $rows->map(fn ($l) => ['id' => (string) $l->id, 'title' => (string) $l->title, 'act_number' => (string) $l->act_number])->all()]];
    }
}
