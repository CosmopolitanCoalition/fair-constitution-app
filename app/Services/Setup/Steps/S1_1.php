<?php

namespace App\Services\Setup\Steps;

use App\Http\Middleware\SetLocale;
use App\Models\InstanceSettings;
use App\Models\User;
use App\Services\Node\FirstRun;
use App\Services\Setup\StepProbes;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Setup flow S1.1 (W-0773): the language. Person step P1, the first page of /setup.
 *
 * The choice goes into the session the way POST /locale puts it there. A signed-in person gets
 * it on users.locale. Before any account exists it is also kept as first_run.language, and the
 * account page carries it onto the owner. An operator account made before the first run (the box
 * has no owner yet) also writes first_run.language, so the first run moves on to the kind page.
 */
class S1_1 extends BaseStepPage
{
    public function authorize(Request $request, array $ctx): bool
    {
        return $request->user() !== null || FirstRun::firstVisitor();
    }

    public function props(Request $request, array $ctx): array
    {
        return [
            'step' => 'language',
            'steps' => FirstRun::STEPS,
            'locales' => self::locales(),
            'locale' => $this->current($request),
        ];
    }

    public function sample(array $ctx): array
    {
        return [
            'step' => 'language',
            'steps' => FirstRun::STEPS,
            'locales' => self::locales(),
            'locale' => \App\Services\Setup\Rehearsal\SampleAnswers::person()['locale'],
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return ['locale' => ['required', 'string', Rule::in(SetLocale::supported())]];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $locale = (string) $data['locale'];
        if ($request->hasSession()) {
            $request->session()->put('locale', $locale);
        }
        $user = $request->user();
        if ($user !== null && $user->locale !== $locale) {
            $user->locale = $locale;
            $user->save();
        }
        $next = null;
        if (FirstRun::available()) {
            $settings = InstanceSettings::current();
            if (FirstRun::open($settings)) {
                // Before any account, the first visitor. An operator account made before the first
                // run (no owner yet) also moves the box on to the kind page, where it becomes the owner.
                $operatorBeforeOwner = DisplaySession::operator($request) && $settings->first_run_owner_id === null;
                if (! FirstRun::anyAccount() || $operatorBeforeOwner) {
                    app(FirstRun::class)->remember(['language' => $locale]);
                }
                $next = '/setup/personal/kind';
            }
        }
        app()->setLocale($locale);

        return ['next' => $next, 'summary' => $locale, 'reload' => true];
    }

    public function probe(?User $user): ?string
    {
        if ($user !== null) {
            // users.locale defaults to 'en', so it never tells. Only a real choice writes the fact.
            return StepProbes::languageChosen($user) ? 'done' : 'not_started';
        }
        $settings = FirstRun::available() ? FirstRun::peek() : null;
        if ($settings === null) {
            return 'not_started';
        }

        return ! empty(FirstRun::record($settings)['language']) && ! FirstRun::anyAccount() ? 'done' : 'not_started';
    }

    /** The current choice: the session, then the person, then the best match of the browser header. */
    private function current(Request $request): string
    {
        $supported = SetLocale::supported();
        $session = $request->hasSession() ? $request->session()->get('locale') : null;
        if (is_string($session) && in_array($session, $supported, true)) {
            return $session;
        }
        $user = $request->user();
        if ($user !== null && in_array($user->locale, $supported, true)) {
            return (string) $user->locale;
        }

        return self::negotiate((string) $request->header('Accept-Language', ''), $supported);
    }

    /** The supported language that best matches the browser header, or English. */
    public static function negotiate(string $header, array $supported): string
    {
        foreach (explode(',', $header) as $part) {
            $tag = strtolower(trim(explode(';', $part)[0]));
            if ($tag === '') {
                continue;
            }
            foreach ($supported as $code) {
                if (strtolower($code) === $tag) {
                    return $code;
                }
            }
            if (str_starts_with($tag, 'zh') && in_array('zh-Hans', $supported, true)) {
                return 'zh-Hans';
            }
            $primary = explode('-', $tag)[0];
            foreach ($supported as $code) {
                if ($primary === strtolower(explode('-', $code)[0])) {
                    return $code;
                }
            }
        }

        return in_array('en', $supported, true) ? 'en' : ($supported[0] ?? 'en');
    }

    /**
     * Every language with a catalogue, each with its own name.
     *
     * @return list<array{code: string, name: string}>
     */
    public static function locales(): array
    {
        $registry = (array) config('locales.locales', []);
        $out = [];
        foreach (SetLocale::supported() as $code) {
            $out[] = ['code' => $code, 'name' => (string) ($registry[$code]['endonym'] ?? $code)];
        }

        return $out;
    }
}
