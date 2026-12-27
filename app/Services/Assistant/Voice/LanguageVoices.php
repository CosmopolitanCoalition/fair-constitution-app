<?php

namespace App\Services\Assistant\Voice;

/**
 * W-0839: the box's own voice for each language of the screens.
 *
 * The box's speech service is wyoming-piper. It downloads a voice of its own list into its data
 * folder the first time a request names it (wyoming_piper handler.py, ensure_voice_exists), so a
 * language below has a voice on the box once the service runs. English is the box's own voice
 * (VOICE_PIPER_VOICE) or the voice the person chose (SpeechStyle::VOICES).
 *
 * VOICE_LANGUAGES (config assistant.voice.languages) limits the list: a comma list of language
 * codes, for a box with no internet or little disk. Empty means every language below.
 *
 * A language with no voice here is spoken by the browser's own voice when it has one, and the
 * first start says so in plain words (c_firststart.no_box_voice).
 */
class LanguageVoices
{
    /**
     * Language code of the screens (config/locales.php) => one Piper voice of that language. Each voice has a
     * row in scripts/install/voice_licences.tsv. A language with no voice that may be given away stays off the
     * list, and its words stay on the screen.
     */
    public const VOICES = [
        'ar' => 'ar_JO-clartts-medium',
        'ca' => 'ca_ES-upc_ona-medium',
        'cs' => 'cs_CZ-jirka-medium',
        'cy' => 'cy_GB-bu_tts-medium',
        'de' => 'de_DE-thorsten-medium',
        'el' => 'el_GR-rapunzelina-medium',
        'es' => 'es_ES-davefx-medium',
        'fa' => 'fa_IR-amir-medium',
        'fi' => 'fi_FI-harri-medium',
        'fr' => 'fr_FR-siwis-medium',
        'hu' => 'hu_HU-anna-medium',
        'is' => 'is_IS-bui-medium',
        'it' => 'it_IT-paola-medium',
        'kk' => 'kk_KZ-issai-high',
        'ne' => 'ne_NP-google-medium',
        'nl' => 'nl_BE-nathalie-medium',
        'no' => 'no_NO-talesyntese-medium',
        'pl' => 'pl_PL-darkman-medium',
        'pt' => 'pt_BR-faber-medium',
        'ro' => 'ro_RO-mihai-medium',
        'ru' => 'ru_RU-denis-medium',
        'sk' => 'sk_SK-lili-medium',
        'sl' => 'sl_SI-artur-medium',
        'sr' => 'sr_RS-serbski_institut-medium',
        'sv' => 'sv_SE-nst-medium',
        'sw' => 'sw_CD-lanfrica-medium',
        'tr' => 'tr_TR-dfki-medium',
        'uk' => 'uk_UA-ukrainian_tts-medium',
        'vi' => 'vi_VN-vais1000-medium',
        'zh-Hans' => 'zh_CN-chaowen-medium',
    ];

    /** The language code of a locale: 'pt-BR' and 'pt_BR' read as 'pt'; 'zh-Hans' stays itself. */
    public static function code(?string $locale): string
    {
        $l = trim((string) $locale);
        if ($l === '') {
            return 'en';
        }
        if (strcasecmp($l, 'zh-Hans') === 0 || stripos($l, 'zh') === 0) {
            return 'zh-Hans';
        }

        return strtolower((string) preg_split('/[-_]/', $l)[0]);
    }

    /** True for English: the box's own voice speaks it. */
    public static function english(?string $locale): bool
    {
        return self::code($locale) === 'en';
    }

    /**
     * The languages the box voice speaks: English, then every language of the list that
     * VOICE_LANGUAGES allows.
     *
     * @return list<string>
     */
    public static function languages(): array
    {
        $allowed = self::allowed();
        $out = ['en'];
        foreach (array_keys(self::VOICES) as $code) {
            if ($allowed === null || in_array($code, $allowed, true)) {
                $out[] = $code;
            }
        }

        return $out;
    }

    /** True when the box voice speaks this language. */
    public static function has(?string $locale): bool
    {
        return in_array(self::code($locale), self::languages(), true);
    }

    /** The Piper voice of a language other than English, or null when the box has none. */
    public static function voiceFor(?string $locale): ?string
    {
        $code = self::code($locale);
        if ($code === 'en' || ! self::has($code)) {
            return null;
        }

        return self::VOICES[$code] ?? null;
    }

    /** @return list<string>|null the codes VOICE_LANGUAGES names; null when it names none */
    private static function allowed(): ?array
    {
        $raw = config('assistant.voice.languages');
        $list = is_array($raw) ? $raw : explode(',', (string) $raw);
        $list = array_values(array_filter(array_map(fn ($c) => self::code((string) $c), array_filter(array_map('trim', $list), 'strlen'))));

        return $list === [] ? null : $list;
    }
}
