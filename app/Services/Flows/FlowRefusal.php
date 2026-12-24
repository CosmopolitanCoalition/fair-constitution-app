<?php

namespace App\Services\Flows;

use App\Domain\Forms\FormRegistry;
use Illuminate\Support\Facades\Log;

/**
 * Lane GF1: a request the flow engine refuses, with the HTTP status the API answers.
 *
 * Lane Q2: this class also owns the words of a refusal for a person. The engine words of a
 * refusal (a ConstitutionalViolation message, a service's reason) can hold a form id
 * ("F-EXE-005") or a word of the jargon list of resources/js/flows/flowTextRules.json
 * ("jurisdiction"). forAPerson() gives the same sentence in plain words: a form id becomes the
 * form's name, a jargon word becomes the plain word. The original sentence goes to the log, so
 * the engine words are kept. The refusal arrives in the language of the reader, so the words put
 * into it go through the translation call too. Every act record of a guided flow passes through record() at one
 * place (FlowActs::perform), and a guide that reads a refusal into a line calls forAPerson().
 */
class FlowRefusal extends \RuntimeException
{
    /** The plain word for each word of the jargon list. */
    public const PLAIN = [
        'node' => 'box', 'nodes' => 'boxes', 'instance' => 'box', 'instances' => 'boxes', 'payload' => 'request',
        'jurisdiction' => 'place', 'jurisdictions' => 'places', 'endpoint' => 'address', 'uuid' => 'id', 'json' => 'data',
        'api' => 'service',
    ];

    /** Words of the list that are ordinary words of another language ("en premiere instance"). They change in English only. */
    private const ENGLISH_ONLY = ['instance', 'instances'];

    /** The record fields a person reads. */
    private const READ_FIELDS = ['reason', 'citation'];

    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    /** The refusal words for a person. The original goes to the log when the words change. */
    public static function forAPerson(?string $text): string
    {
        $raw = (string) $text;
        $rules = FlowText::rules();
        // A form name at the start of a sentence starts with a capital letter.
        $out = (string) preg_replace_callback('/(^|[.?!]\s+)?('.$rules['form_id'].')/u', fn (array $m) => $m[1].(
            $m[0] !== $m[2] || str_starts_with($raw, $m[0]) ? self::capital(self::formName($m[2])) : self::formName($m[2])), $raw);
        $english = str_starts_with(app()->getLocale(), 'en');
        foreach ((array) $rules['jargon'] as $word) {
            if (! $english && in_array(strtolower((string) $word), self::ENGLISH_ONLY, true)) {
                continue;
            }
            $plain = isset(self::PLAIN[strtolower((string) $word)]) ? __(self::PLAIN[strtolower((string) $word)]) : __('it');
            $out = (string) preg_replace_callback('/(?<![A-Za-z0-9_-])'.preg_quote((string) $word, '/').'(?![A-Za-z0-9_-])/iu',
                fn (array $m) => ctype_upper(substr($m[0], 0, 1)) ? self::capital($plain) : $plain, $out);
        }
        if ($out !== $raw) {
            Log::info('flows.refusal.words', ['original' => $raw]);
        }

        return $out;
    }

    /** An act record with the fields a person reads in plain words. Other records pass unchanged. */
    public static function record(array $record): array
    {
        foreach (self::READ_FIELDS as $field) {
            if (is_string($record[$field] ?? null) && $record[$field] !== '') {
                $record[$field] = self::forAPerson($record[$field]);
            }
        }
        // The moves of the sample others in practice show on the same screen.
        if (is_array($record['others'] ?? null)) {
            $record['others'] = array_map(fn ($o) => is_array($o) ? self::record($o) : $o, $record['others']);
        }

        return $record;
    }

    private static function formName(string $id): string
    {
        try {
            $name = (string) (FormRegistry::meta($id)['name'] ?? '');
        } catch (\InvalidArgumentException) {
            $name = '';
        }

        if ($name === '') {
            return __('this form');
        }

        // Only English writes the name of a form in small letters inside a sentence for certain.
        return __('the :form form', ['form' => str_starts_with(app()->getLocale(), 'en') ? mb_strtolower($name) : $name]);
    }

    private static function capital(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }
}
