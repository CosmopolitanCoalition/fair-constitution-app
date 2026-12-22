<?php

namespace App\Services\Broadcast;

use App\Models\User;
use App\Services\Assistant\VoiceCommands;
use App\Services\Flows\Spoken\SpokenWords;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0544: the repeater by voice.
 *
 *   "send my streams through Birch box"            the person's streams go through that box
 *   "send my streams straight from this box"       they go to the services from here again
 *   "where do my streams go through"               the choice in force
 *   "let Ash box send streams through this box"    opens the page with the boxes; the owner presses Allow, by voice too
 *   "stop Ash box from sending streams through this box"   the owner takes the permission back at once
 */
class SpokenRepeater
{
    public const PAGE = '/broadcasts/send';

    public function __construct(private readonly Repeaters $repeaters, private readonly SpokenWords $words) {}

    /** What to say back, or null when the words are not about a repeater. $t is lower case with no punctuation. */
    public function handle(string $uid, string $t): ?string
    {
        $act = self::parse($t);
        if ($act === null || ! Repeaters::ready() || ($user = User::query()->find($uid)) === null) {
            return null;
        }
        $view = $this->repeaters->view($user);
        $now = collect($view['held'])->firstWhere('id', $view['chosen']);
        switch ($act[0]) {
            case 'which':
                return $now ? $this->say($user, 'spoken_rbx_through', ['box' => $now['name']]) : $this->say($user, 'spoken_rbx_straight');
            case 'straight':
                $this->repeaters->choose($uid, null);

                return $this->say($user, 'spoken_rbx_straight');
            case 'through':
                $box = self::named($act[1], $view['held']);
                if ($box === null || ! $box['active']) {
                    return $this->say($user, 'spoken_rbx_unknown', ['box' => $act[1]]);
                }

                return $this->repeaters->choose($uid, (string) $box['id']) ?? $this->say($user, 'spoken_rbx_through', ['box' => $box['name']]);
            case 'permit':
                if (! $view['owner']) {
                    return $this->say($user, 'spoken_rbx_not_owner');
                }
                VoiceCommands::sendToScreen($uid, 'nav', self::PAGE);

                return $this->say($user, 'spoken_rbx_permit');
            default:
                if (! $view['owner']) {
                    return $this->say($user, 'spoken_rbx_not_owner');
                }
                $box = self::named($act[1], $view['given']);
                if ($box === null) {
                    return $this->say($user, 'spoken_rbx_not_given', ['box' => $act[1]]);
                }

                return $this->repeaters->withdraw($user, (string) $box['id']) ?? $this->say($user, 'spoken_rbx_withdrawn', ['box' => $box['name']]);
        }
    }

    /** @return array{0: string, 1: string}|null the act and the spoken name of a box */
    public static function parse(string $t): ?array
    {
        $streams = '(?:my |the )?(?:streams?|broadcasts?)';
        if (preg_match('/^(?:send|stream) '.$streams.' (?:straight |directly )?from this box$|^stop using (?:the|my) repeater$|^(?:stream|broadcast) (?:straight|directly) from this box$/', $t)) {
            return ['straight', ''];
        }
        if (preg_match('/^(?:where do '.$streams.' go through|(?:which|what) repeater (?:do i use|is on|am i using)|(?:which|what) box do '.$streams.' go through)$/', $t)) {
            return ['which', ''];
        }
        if (preg_match('/^(?:let|allow) (.+?) (?:to )?(?:send|put) (?:its )?streams? through this box$/', $t, $m)) {
            return ['permit', $m[1]];
        }
        if (preg_match('/^(?:stop|do not let|dont let) (.+?) (?:from )?(?:send|sending|put|putting) (?:its )?streams? through this box$/', $t, $m)) {
            return ['withdraw', $m[1]];
        }
        if (preg_match('/^send '.$streams.' through (?:the )?(.+)$/', $t, $m) || preg_match('/^use (.+) as (?:my |the )?repeater$/', $t, $m)) {
            return ['through', $m[1]];
        }

        return null;
    }

    /** The one box a spoken name means: its exact name, else the only name that holds the words. */
    private static function named(string $spoken, array $boxes): ?array
    {
        $plain = fn (string $s) => trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower($s))));
        $exact = array_values(array_filter($boxes, fn ($b) => $plain($b['name']) === $spoken));
        $part = array_values(array_filter($boxes, fn ($b) => str_contains(' '.$plain($b['name']).' ', ' '.$spoken.' ')));

        return $exact[0] ?? (count($part) === 1 ? $part[0] : null);
    }

    private function say(User $user, string $key, array $args = []): string
    {
        $locale = rescue(fn () => DB::table('users')->where('id', $user->id)->value('locale'), null, false);

        return $this->words->t(['catalogue' => SpokenWords::SHARED], $key, $args, is_string($locale) ? $locale : 'en');
    }
}
