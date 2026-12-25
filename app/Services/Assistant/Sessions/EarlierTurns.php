<?php

namespace App\Services\Assistant\Sessions;

use App\Services\Assistant\Locked\LockedAnswers;
use App\Services\Assistant\TurnRedactor;
use App\Services\Assistant\Voice\CommandWords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1113 - finds what was said long ago in one saved conversation.
 *
 * A summary of a long conversation loses details. The messages behind it stay stored, so the ones
 * that share words with the new message are read again and given to the model as a few short lines.
 * Nothing outside this one conversation is read. No model is asked.
 *
 * An answer that used a tool is left out: it may repeat text that other people wrote, and such text
 * is data the approval rule must see (ReadContent). The fixed sentences that stand for a ballot
 * choice or a locked item are left out too. A saved chat from before this row holds its words as
 * typed, so a password or a key in such a line is taken out here.
 */
class EarlierTurns
{
    /** The most lines given to the model. */
    public const LINES = 4;

    /** The longest line, in characters. */
    private const LINE = 300;

    /** The most folded messages read for one question, the newest first. */
    private const READ = 5000;

    /** The most words of a question that are looked for. */
    private const WORDS = 8;

    /** @return list<string> the lines, the oldest first */
    public function lines(object $conversation, string $message): array
    {
        $seq = $conversation->summary_seq ?? null;
        $through = $conversation->summary_through ?? null;
        $words = self::words($message);
        if ($words === [] || ($seq === null && empty($through))) {
            return [];
        }
        $folded = DB::table('assistant_messages')->where('conversation_id', $conversation->id)
            ->where(function ($w) use ($seq, $through) {
                if ($seq !== null) {
                    $w->where('seq', '<=', (int) $seq);
                }
                if (! empty($through)) {
                    $w->orWhere(fn ($n) => $n->whereNull('seq')->where('created_at', '<=', $through));
                }
            })
            ->where(fn ($w) => $w->where('role', 'user')->orWhereNull('tool')->orWhereIn('tool', ['', 'memory', 'propose_memory']))
            ->whereNotIn('body', [__(TurnRedactor::BALLOT), __(LockedAnswers::STORED)])
            ->orderByDesc('created_at')->limit(self::READ)->select(['id', 'role', 'body', 'created_at', 'user_id']);
        $hit = 'case when lower(body) like ? then 1 else 0 end';
        $score = implode(' + ', array_fill(0, count($words), $hit));
        $like = array_map(fn ($w) => '%'.$w.'%', $words);
        $rows = DB::query()->fromSub($folded, 'm')->whereRaw("($score) > 0", $like)
            ->orderByRaw("($score) desc", $like)->orderByDesc('created_at')->orderBy('id')->limit(self::LINES)->get(['role', 'body', 'created_at', 'user_id']);
        $names = ConversationRows::shared($conversation) ? ConversationRows::names($rows) : [];

        return $rows->sortBy('created_at')->map(fn ($m) => substr((string) $m->created_at, 0, 10).' '
            .($m->role === 'assistant' ? 'Assistant: ' : 'Person: ').ConversationRows::said($m, $names, self::around(TurnRedactor::text((string) $m->body), $words)))->values()->all();
    }

    /**
     * The subject words of a text as they are written, in lower case. Letters and digits only, so
     * a word is safe inside a LIKE pattern.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', mb_strtolower($text), $found);
        $lex = CommandWords::current();
        $out = [];
        foreach ($found[0] as $w) {
            if (mb_strlen($w) >= 3 && ! $lex->isEither('memory_small_words', CommandWords::norm($w))) {
                $out[] = mb_strlen($w) > 3 && str_ends_with($w, 's') ? mb_substr($w, 0, -1) : $w;
            }
        }
        $out = array_values(array_unique($out));
        // The longest words say the most about the subject.
        usort($out, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return array_slice($out, 0, self::WORDS);
    }

    /**
     * The part of a long message around the first word that matched.
     *
     * @param  list<string>  $words
     */
    private static function around(string $body, array $words): string
    {
        $body = trim((string) preg_replace('/\s+/u', ' ', $body));
        if (mb_strlen($body) <= self::LINE) {
            return $body;
        }
        $low = mb_strtolower($body);
        $at = 0;
        foreach ($words as $w) {
            if (($p = mb_strpos($low, $w)) !== false) {
                $at = max(0, $p - intdiv(self::LINE, 3));
                break;
            }
        }

        return ($at > 0 ? '...' : '').Str::limit(mb_substr($body, $at), self::LINE);
    }
}
