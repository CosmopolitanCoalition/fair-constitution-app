<?php

namespace App\Services\Flows\Spoken\Screens;

use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenScreen;
use App\Services\Flows\Spoken\SpokenStep;

/**
 * Lane F29-W1: the spoken form of a ranking screen. "Say the names in your order." The order is
 * read back. A yes keeps it.
 *
 *   ballot-rank  (screens/BallotRank.vue) a ballot is SECRET. The run keeps only { ready: true },
 *                as the screen does. The order goes to the cast step as a sealed value: it travels
 *                in the closed token of the voice loop only (SpokenCarry), is said aloud to the
 *                person and is shown, logged and stored nowhere.
 *   board-rank   (screens/BoardRank.vue) a board vote is PUBLIC. The run keeps the order as the
 *                step's answer ({ rankings, names }), as the screen does.
 */
final class RankingSpoken implements SpokenScreen
{
    public function ask(SpokenStep $step): array
    {
        $secret = self::secret($step);
        $list = $this->list($step);
        if ($list === null) {
            return ['say' => [$step->t('spoken_read_failed')], 'wants' => 'next'];
        }
        $say = $step->practice() ? [$step->t($secret ? 'rb_practice_note' : 'bc_practice_note')] : [];
        foreach ($list as $i => $c) {
            $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => $c['label']]);
        }
        $order = $this->pending($step, $list);
        if ($order !== []) {
            return ['say' => array_merge($say, $this->readBack($step, $list, $order)), 'wants' => 'names', 'sealed' => $secret, 'private' => $secret];
        }
        $say[] = $step->t('spoken_rank_how');
        if ($secret) {
            $say[] = $step->t('spoken_rank_secret');
        }

        return ['say' => $say, 'wants' => 'names', 'sealed' => $secret];
    }

    public function hear(SpokenStep $step, string $said): array
    {
        $secret = self::secret($step);
        $list = $this->list($step);
        if ($list === null) {
            return ['say' => [$step->t('spoken_read_failed')]];
        }
        $order = $this->pending($step, $list);
        // Lane V1 (W-0962): "read my ballot" reads the held order back in a private turn; "cast my ballot" is the yes to it.
        $word = $secret ? (SpokenLexicon::current()->ballot(SpokenAnswers::norm($said))['kind'] ?? null) : null;
        if ($word === 'read' || ($word === 'cast' && $order === [])) {
            return $order !== []
                ? ['say' => $this->readBack($step, $list, $order), 'sealed' => true, 'private' => true, 'wants' => 'yes']
                : ['say' => [$step->t('spoken_rank_none'), $step->t('spoken_rank_how')], 'sealed' => true, 'wants' => 'names'];
        }
        $yes = $order !== [] ? ($word === 'cast' ? true : SpokenAnswers::yesNo($said)) : null;
        if ($yes === true) {
            $ids = array_map(fn ($i) => $list[$i]['id'], $order);
            $names = array_map(fn ($i) => $list[$i]['name'], $order);
            $lines = [];
            foreach ($names as $n => $name) {
                $lines[] = $step->t('spoken_option', ['n' => $n + 1, 'label' => $name]);
            }

            return $secret
                ? ['say' => [$step->t('spoken_rank_kept')], 'answer' => ['ready' => true], 'pending' => null, 'next' => true,
                    'hold' => ['rankings' => $ids], 'hold_say' => array_merge([$step->t('spoken_rank_back')], $lines)]
                : ['say' => [$step->t('spoken_rank_kept')], 'answer' => ['rankings' => $ids, 'names' => $names], 'pending' => null, 'next' => true];
        }
        if ($yes === false) {
            return ['say' => [$step->t('spoken_rank_how')], 'pending' => null, 'sealed' => $secret, 'wants' => 'names'];
        }
        $r = SpokenAnswers::names($said, array_column($list, 'name'));
        $faults = [];
        foreach ($r['unknown'] as $w) {
            $faults[] = $step->t('spoken_rank_unknown', ['word' => $w]);
        }
        foreach ($r['two'] as $w) {
            $faults[] = $step->t('spoken_rank_two', ['word' => $w]);
        }
        foreach ($r['twice'] as $i) {
            $faults[] = $step->t('spoken_rank_twice', ['name' => $list[$i]['name']]);
        }
        if ($faults === [] && $r['order'] === []) {
            $faults[] = $step->t('spoken_again_text');
        }
        if ($faults !== []) {
            // Nothing is kept from an answer that was not understood in full.
            return ['say' => array_merge($faults, [$step->t('spoken_rank_how')]), 'pending' => null, 'sealed' => $secret, 'private' => $secret, 'wants' => 'names'];
        }

        // Lane V1 (W-0962): one name with a place ("rank Maria second") moves that name in the held order.
        if ($secret && $order !== [] && count($r['order']) === 1 && ($place = self::place($said)) !== null) {
            $kept = array_values(array_filter($order, fn ($i) => $i !== $r['order'][0]));
            array_splice($kept, min($place - 1, count($kept)), 0, [$r['order'][0]]);
            $r['order'] = $kept;
        }

        return ['say' => $this->readBack($step, $list, $r['order']), 'pending' => ['order' => array_map(fn ($i) => $list[$i]['id'], $r['order'])],
            'sealed' => $secret, 'private' => $secret, 'wants' => 'yes'];
    }

    /** The place said last in the words ("second", "2", "number two"), or null. */
    private static function place(string $said): ?int
    {
        $lex = SpokenLexicon::current();
        $n = null;
        // The words after the last place where a word may begin. In a script with no spaces the longest such word that is a number.
        $norm = SpokenAnswers::norm($said);
        foreach ([...array_column(array_slice(\App\Services\Flows\Spoken\SpokenScript::cuts($norm), 1), 1), $norm] as $last) {
            if (str_contains($last, ' ')) {
                break;
            }
            $found = ctype_digit($last) ? (int) $last : ($lex->number($last) ?? (\App\Services\Flows\Spoken\SpokenScript::unspaced($last) ? SpokenAnswers::number($last) : null));
            $n = $found ?? $n;
        }

        return $n !== null && $n >= 1 && $n <= 50 ? $n : null;
    }

    private static function secret(SpokenStep $step): bool
    {
        return ($step->step['spoken'] ?? null) === 'ballot-rank';
    }

    /**
     * The people to rank, as the screen lists them.
     *
     * @return list<array{id: string, name: string, label: string}>|null
     */
    private function list(SpokenStep $step): ?array
    {
        $got = $step->read();
        if ($got === null) {
            return null;
        }
        if (self::secret($step)) {
            if (empty($got['open'])) {
                return null;
            }

            return array_values(array_map(fn ($c) => ['id' => (string) $c['id'], 'name' => (string) $c['name'], 'label' => (string) $c['name']], (array) ($got['candidates'] ?? [])));
        }
        if (! is_array($got['members'] ?? null)) {
            return null;
        }

        return array_values(array_map(fn ($m) => ['id' => (string) $m['id'], 'name' => (string) $m['name'],
            'label' => ! empty($m['mine']) ? $step->t('bc_board_you', ['name' => (string) $m['name']]) : (string) $m['name']], $got['members']));
    }

    /**
     * The order that waits for a yes, as indexes of the list. An id the list no longer holds drops the whole order.
     *
     * @return list<int>
     */
    private function pending(SpokenStep $step, array $list): array
    {
        $ids = array_column($list, 'id');
        $out = [];
        foreach ((array) ($step->pending['order'] ?? []) as $id) {
            $i = array_search($id, $ids, true);
            if ($i === false) {
                return [];
            }
            $out[] = (int) $i;
        }

        return $out;
    }

    /** @return list<string> */
    private function readBack(SpokenStep $step, array $list, array $order): array
    {
        $say = [$step->t('spoken_rank_back')];
        foreach (array_values($order) as $n => $i) {
            $say[] = $step->t('spoken_option', ['n' => $n + 1, 'label' => $list[$i]['name']]);
        }
        $say[] = $step->t('spoken_rank_confirm');

        return $say;
    }
}
