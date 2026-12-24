<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\Setup\SetupProgress;
use App\Support\SetupContext;
use Illuminate\Http\Request;

/**
 * W-0519 - the assistant guides setup. From the first login the assistant knows which setup steps
 * of the person (and of the box, for its owner) are still open, and in which order. It reads the
 * one source of setup progress, the Finish setting up card (SetupProgress::card), so the assistant,
 * the card and the setup pages always agree.
 *
 * Two uses:
 *   - with no model, the words "help me set up" (see asks()) get a plain answer: the next open
 *     steps with the address of each;
 *   - with a model, a question about setup carries the same list in the instructions, so the
 *     model answers from the real state and never guesses a step.
 *
 * Step titles are the English text of the setup flow catalogue (c_setupflow, "<slug>_title").
 */
final class SetupGuide
{
    /** How many open steps an answer names. */
    public const SHOWN = 3;

    /** Words that ask the assistant for setup help. Whole phrases inside the words, after normalizing. */
    public const PHRASES = [
        'help me set up', 'help me setup', 'help me with setup', 'help me with the setup', 'guide me through setup', 'guide me through the setup',
        'guide my setup', 'guide the setup', 'what should i set up', 'what do i set up', 'what is left to set up', 'whats left to set up',
        'what is next in setup', 'next setup step', 'finish setting up', 'setup help', 'set up help', 'continue setup', 'continue the setup',
    ];

    /** @var array<string, string>|null the English step titles, read once */
    private ?array $titles = null;

    public function __construct(private readonly SetupProgress $progress) {}

    /** True when the words ask for setup help. $norm is lower case with single spaces. */
    public static function asks(string $norm): bool
    {
        $norm = ' '.preg_replace('/[^a-z0-9 ]+/', '', $norm).' ';
        foreach (self::PHRASES as $p) {
            if (str_contains($norm, ' '.$p.' ')) {
                return true;
            }
        }

        return false;
    }

    /** True when the words are about setup at all, so the model gets the list. */
    public static function about(string $norm): bool
    {
        return self::asks($norm) || (bool) preg_match('/\b(set ?up|setup|setting up)\b/', $norm);
    }

    /**
     * The open setup steps of this person, in walk order: id, title and the address that opens it.
     * Never throws: when the steps cannot be read the list is empty.
     *
     * @return list<array{id: string, title: string, href: string}>
     */
    public function open(string $userId, ?Request $request = null): array
    {
        $user = User::query()->find($userId);
        if ($user === null) {
            return [];
        }
        $request ??= request();
        if ($request->user() === null || (string) $request->user()->id !== $userId) {
            $request = clone $request;
            $request->setUserResolver(fn () => $user);
        }

        return rescue(function () use ($request, $user) {
            $card = $this->progress->card(SetupContext::real($request), $user);
            $out = [];
            foreach ($card['stages'] as $stage) {
                foreach ($stage['steps'] as $step) {
                    if (in_array($step['state'], ['done', 'skipped'], true)) {
                        continue;
                    }
                    $out[] = ['id' => (string) $step['id'], 'title' => $this->title((string) $step['id']), 'href' => $step['built'] ? '/setup/walk/'.$step['id'] : (string) $step['href']];
                }
            }

            return $out;
        }, [], false);
    }

    /** The plain answer to "help me set up". */
    public function answer(string $userId, ?Request $request = null): string
    {
        $open = $this->open($userId, $request);
        if ($open === []) {
            return __('Your setup is finished. Nothing is left on the Finish setting up list. You can change any choice later under Settings.');
        }
        $lines = [];
        foreach (array_slice($open, 0, self::SHOWN) as $i => $step) {
            $lines[] = ($i + 1).'. '.$step['title'].': '.$step['href'];
        }
        $more = count($open) - count($lines);

        return __("Here is what is next in your setup. Start with the first one.\n:lines:value\nSay \"help me set up\" again when you are done with one.", ['lines' => implode("\n", $lines), 'value' => ($more > 0 ? "\n".trans_choice('{1} :count more step is on the Finish setting up list.|[2,*] :count more steps are on the Finish setting up list.', $more, ['count' => $more]) : '')]);
    }

    /** The lines the model gets with a question about setup. Empty when nothing is open. */
    public function promptLines(string $userId, ?Request $request = null): string
    {
        $open = $this->open($userId, $request);
        if ($open === []) {
            return "\n\nThe person's setup is finished. Nothing is left on the Finish setting up list.";
        }

        return "\n\nThe person's setup steps that are still open, in the order to do them. Guide them through these, one at a time, and give the address:\n"
            .implode("\n", array_map(fn ($s) => '- '.$s['title'].' ('.$s['href'].')', array_slice($open, 0, 10)));
    }

    /** The English title of a step, from the setup flow catalogue. The id when no title exists. */
    public function title(string $id): string
    {
        if ($this->titles === null) {
            $file = resource_path('js/i18n/locales/en/c_setupflow.json');
            $all = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            $this->titles = is_array($all) ? array_filter($all, 'is_string') : [];
        }

        return $this->titles[str_replace('.', '_', $id).'_title'] ?? $id;
    }
}
