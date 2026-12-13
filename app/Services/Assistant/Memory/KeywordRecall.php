<?php

namespace App\Services\Assistant\Memory;

/**
 * Recall by shared words and recency. No outside service is used.
 *
 * A memory joins the result when it shares a word with the question, or when the person pinned it.
 * More shared words rank higher. A pin counts a little more than one shared word. A recent use and a
 * high confidence break ties.
 */
class KeywordRecall implements MemoryRecall
{
    /** Small words that say nothing about the subject. */
    private const STOP = [
        'the', 'and', 'for', 'that', 'this', 'with', 'you', 'your', 'are', 'was', 'were', 'has', 'have', 'had', 'what', 'when', 'where', 'who', 'how',
        'why', 'can', 'could', 'would', 'should', 'does', 'did', 'not', 'but', 'about', 'from', 'into', 'our', 'his', 'her', 'its', 'they', 'them',
        'their', 'there', 'here', 'please', 'will', 'know', 'remember', 'forget', 'tell', 'any', 'all', 'some', 'person', 'mine', 'myself',
    ];

    public function rank(string $query, array $memories, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }
        $want = self::words($query);
        $now = time();
        $scored = [];
        foreach ($memories as $m) {
            $match = count(array_intersect($want, self::words((string) ($m['text'] ?? ''))));
            if ($match === 0 && empty($m['pinned'])) {
                continue;
            }
            $at = strtotime((string) ($m['last_used_at'] ?? $m['created_at'] ?? '')) ?: 0;
            $days = max(0, ($now - $at) / 86400);
            // Recency adds at most 3 points and fades over about a month.
            $score = $match * 10 + (empty($m['pinned']) ? 0 : 15) + 3 / (1 + $days / 10) + ((int) ($m['confidence'] ?? 0)) / 100;
            $scored[] = ['score' => $score, 'memory' => $m + ['match' => $match]];
        }
        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp((string) $a['memory']['id'], (string) $b['memory']['id']));

        return array_map(fn ($s) => $s['memory'], array_slice($scored, 0, $limit));
    }

    /**
     * The subject words of a text: lower case, three letters or more, no small words, a final "s" dropped.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower(str_replace(["'", '’'], '', $text)), $found);
        $out = [];
        foreach ($found[0] as $w) {
            if (mb_strlen($w) < 3 || in_array($w, self::STOP, true)) {
                continue;
            }
            $out[] = mb_strlen($w) > 3 && str_ends_with($w, 's') ? mb_substr($w, 0, -1) : $w;
        }

        return array_values(array_unique($out));
    }
}
