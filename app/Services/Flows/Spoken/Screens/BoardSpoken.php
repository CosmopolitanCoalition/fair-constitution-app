<?php

namespace App\Services\Flows\Spoken\Screens;

use App\Services\Flows\Spoken\SpokenScreen;
use App\Services\Flows\Spoken\SpokenStep;

/**
 * Lane F29-W1: the spoken forms of the board-chair-vote screens that are not the ranking itself.
 *
 *   board-seats   (screens/BoardSeats.vue) says who sits on the board and why the worker side has
 *                 its size, and keeps the same answer the screen keeps: { why, organization_id, vote_open }.
 *   board-result  (screens/BoardResult.vue) says the state of the chair ballot: open, closed with
 *                 the new chair, or replaced.
 */
final class BoardSpoken implements SpokenScreen
{
    public function ask(SpokenStep $step): array
    {
        return ($step->step['spoken'] ?? null) === 'board-seats' ? $this->seats($step) : $this->result($step);
    }

    public function hear(SpokenStep $step, string $said): array
    {
        return ['say' => [$step->t('spoken_help_next')]];
    }

    private function seats(SpokenStep $step): array
    {
        $got = $step->read();
        if ($got === null) {
            return ['say' => [$step->t('spoken_read_failed')], 'wants' => 'next'];
        }
        $open = ! empty($got['open']);
        $why = $open ? 'open' : (string) ($got['why'] ?? 'none');
        $answer = $open ? ['why' => 'open', 'organization_id' => $got['organization_id'] ?? null, 'vote_open' => ! empty($got['vote_open'])] : ['why' => $why];
        if ($why === 'none') {
            return ['say' => [$step->t('bc_board_none')], 'wants' => 'next', 'answer' => $answer];
        }
        $side = fn (string $s) => count(array_filter((array) ($got['members'] ?? []), fn ($m) => ($m['side'] ?? null) === $s));
        $say = $step->practice() ? [$step->t('bc_practice_note')] : [];
        if (! empty($got['organization'])) {
            $say[] = rtrim((string) $got['organization'], '.').'.';
        }
        $say[] = $step->t('bc_board_owner', ['n' => $side('owner')]).'.';
        $say[] = $step->t('bc_board_worker', ['n' => $side('worker')]).'.';
        $say[] = $step->t('bc_board_why', ['workers' => $got['workers'] ?? '', 'count' => $got['workers'] ?? '', 'min' => $got['first_worker_seat_at'] ?? '', 'par' => $got['parity_at'] ?? '']);
        $say[] = $step->t('bc_board_rule', ['n' => $got['worker_seats_by_rule'] ?? '']);
        if ($why === 'chair') {
            $say[] = $step->t('bc_board_chair', ['name' => $got['chair'] ?? '']);
        } elseif ($why === 'voted') {
            $say[] = $step->t('bc_board_voted');
        }

        return ['say' => $say, 'wants' => 'next', 'answer' => $answer];
    }

    private function result(SpokenStep $step): array
    {
        $got = $step->read();
        if ($got === null) {
            return ['say' => [$step->t('spoken_read_failed')], 'wants' => 'next'];
        }
        $say = $step->practice() ? [$step->t('bc_practice_note')] : [];
        $say[] = match ($got['state'] ?? 'none') {
            'open' => $step->t('bc_result_open', ['cast' => $got['cast'] ?? '', 'serving' => $got['serving'] ?? '']),
            'replaced' => $step->t('bc_result_replaced'),
            'closed' => ! empty($got['winner']) ? $step->t('bc_result_winner', ['name' => $got['winner']]) : $step->t('bc_result_failed'),
            default => $step->t('bc_result_none'),
        };
        if (($got['state'] ?? null) === 'closed') {
            $say[] = $step->t('bc_result_how');
        }

        return ['say' => $say, 'wants' => 'next'];
    }
}
