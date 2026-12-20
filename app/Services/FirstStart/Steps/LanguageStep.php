<?php

namespace App\Services\FirstStart\Steps;

use App\Http\Middleware\SetLocale;
use App\Models\InstanceSettings;
use App\Services\Assistant\Voice\LanguageVoices;
use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\FirstStartStep;
use App\Services\Node\FirstRun;
use App\Services\Setup\Steps\S1_1;
use Illuminate\Validation\Rule;

/**
 * Lane S1, step "language": the language of the screens and the voice. The same effect as setup S1.1:
 * the session locale, the person's users.locale, and first_run.language before any account exists
 * (the account page carries it onto the owner, and the setup path skips its own language page).
 */
class LanguageStep implements FirstStartStep
{
    public function data(FirstStartContext $ctx): array
    {
        // W-0839: the languages the box's own voice speaks; the page says so in plain words for the rest.
        return ['locales' => S1_1::locales(), 'current' => $this->current($ctx), 'box_voices' => LanguageVoices::languages()];
    }

    public function rules(FirstStartContext $ctx): array
    {
        return ['locale' => ['required', 'string', Rule::in(SetLocale::supported())]];
    }

    public function apply(FirstStartContext $ctx, array $values): array
    {
        $locale = (string) $values['locale'];
        if (! in_array($locale, SetLocale::supported(), true)) {
            return ['locale' => $this->current($ctx)];
        }
        if ($ctx->request?->hasSession()) {
            $ctx->request->session()->put('locale', $locale);
        }
        if ($ctx->user !== null && $ctx->user->locale !== $locale) {
            $ctx->user->locale = $locale;
            $ctx->user->save();
        }
        if ($ctx->mode === 'box' && FirstRun::available()) {
            $settings = FirstRun::peek() ?? InstanceSettings::current();
            if (FirstRun::open($settings) && ! FirstRun::anyAccount()) {
                app(FirstRun::class)->remember(['language' => $locale]);
            }
        }
        app()->setLocale($locale);

        return ['locale' => $locale];
    }

    private function current(FirstStartContext $ctx): string
    {
        $supported = SetLocale::supported();
        $session = $ctx->request?->hasSession() ? $ctx->request->session()->get('locale') : null;
        if (is_string($session) && in_array($session, $supported, true)) {
            return $session;
        }
        if ($ctx->user !== null && in_array($ctx->user->locale, $supported, true)) {
            return (string) $ctx->user->locale;
        }

        return S1_1::negotiate((string) $ctx->request?->header('Accept-Language', ''), $supported);
    }
}
