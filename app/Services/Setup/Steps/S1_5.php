<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Assistant\GetToKnow;
use App\Services\Assistant\NodeAssistant;
use Illuminate\Http\Request;

/**
 * Setup flow S1.5, person step P3 (W-0776): meet your assistant, getting to know you.
 *
 * The page is Node/AssistantStart, part 'get_to_know'. 'Hi. I can help without an AI model.'
 * Then one question per screen, each with Skip (GetToKnow::questions: fewer for a child). Each
 * answer shows 'I will remember: ...' with Keep or Skip. The save writes the kept answers through
 * GetToKnow (memories, quiet hours, one guide note, the help tiles as step state) and finishes
 * the first-login step. The last screen lists what the assistant knows.
 *
 * The step works with no node assistant settings row: the answers are stored and the page says
 * the assistant is not set up yet. The probe reads assistant_first_steps.
 */
class S1_5 extends BaseStepPage
{
    /** Requests that work with no model. The label is a text key; 'say' is the phrase the router knows. */
    public const EXAMPLES = [
        ['key' => 'c_setuppersonal.example_today', 'say' => 'What is on today'],
        ['key' => 'c_setuppersonal.example_task', 'say' => 'Add a task buy milk'],
        ['key' => 'c_setuppersonal.example_brief', 'say' => 'Brief me'],
    ];

    public function component(): string
    {
        return 'Node/AssistantStart';
    }

    public function part(): string
    {
        return 'get_to_know';
    }

    public function props(Request $request, array $ctx): array
    {
        return self::pageProps((string) $request->user()->id, $ctx['role'] ?? null);
    }

    /** The props of the page for one person. NodeAssistantController::start shows the same page. */
    public static function pageProps(string $userId, ?string $role): array
    {
        $node = app(NodeAssistant::class);
        $know = app(GetToKnow::class);

        return [
            'status' => $node->statusFor($userId),
            'finished' => $node->firstStepDone($userId),
            'examples' => \App\Support\Words::of(self::EXAMPLES),
            'interview' => [
                'questions' => GetToKnow::questions($role),
                'tiles' => GetToKnow::TILES,
                'memory_on' => $know->memoryOn($userId),
                'assistant_set_up' => $node->isSetUp(),
                'chosen' => $know->tiles($userId),
                'known' => $know->known($userId),
            ],
        ];
    }

    public function sample(array $ctx): array
    {
        return [
            'status' => ['source' => 'none', 'daily_requests' => 0, 'used' => 0],
            'finished' => false,
            'examples' => \App\Support\Words::of(self::EXAMPLES),
            'interview' => [
                'questions' => GetToKnow::questions($ctx['role'] ?? null),
                'tiles' => GetToKnow::TILES,
                'memory_on' => true,
                'assistant_set_up' => false,
                'chosen' => [],
                'known' => [],
            ],
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return GetToKnow::rules();
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $out = app(GetToKnow::class)->save((string) $request->user()->id, $data, $ctx['role'] ?? null);
        $count = count($out['kept']) + ($out['quiet'] && $out['kept'] === [] ? 1 : 0);

        // The page opens again on its last screen: what the assistant now knows.
        return [
            'next' => \App\Support\SetupRun::STEP_PATH.$this->id(),
            'summary' => trans_choice(':n answer kept|:n answers kept', $count, ['n' => $count]),
            'reload' => false,
        ];
    }

    public function probe(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }
        $node = app(NodeAssistant::class);
        if (! $node->ready()) {
            return null;
        }

        return $node->firstStepDone((string) $user->id) ? 'done' : 'not_started';
    }
}
