<?php

namespace Tests\Feature;

use App\Services\Dav\VCard;
use App\Services\Payments\Money;
use App\Support\CountedWords;
use App\Support\MarkedText;
use App\Support\PagePlural;
use App\Support\PersonName;
use App\Support\ReaderLanguage;
use Tests\TestCase;

/**
 * W-1110: lists, money, numbers kept as text, names of persons and counted texts of the SERVER follow
 * the language of the reader. The pages have the same rules (tests/js/textFormats.test.mjs and
 * tests/js/countOf.test.mjs). The last tests are scan pins. No database.
 */
class ReaderTextFormatsTest extends TestCase
{
    public function test_a_list_takes_the_marks_and_words_of_the_language(): void
    {
        $abc = ['A', 'B', 'C'];
        $this->assertSame('A, B, C', ReaderLanguage::list($abc));
        $this->assertSame('A, B, and C', ReaderLanguage::listAnd($abc));
        $this->assertSame('A or B', ReaderLanguage::listOr(['A', 'B']));
        $this->assertSame('A, B und C', ReaderLanguage::listAnd($abc, 'de'));
        $this->assertSame('A、B、C', ReaderLanguage::list($abc, 'ja'));
        $this->assertSame('A、B和C', ReaderLanguage::listAnd($abc, 'zh-Hans'));
        $this->assertSame('A وB وC', ReaderLanguage::listAnd($abc, 'ar'));
        $this->assertSame('Ana e Inés', ReaderLanguage::listAnd(['Ana', 'Inés'], 'es'));
        $this->assertSame('siete u ocho', ReaderLanguage::listOr(['siete', 'ocho'], 'es'));
        $this->assertSame('A', ReaderLanguage::list([null, 'A', ''], 'de'));
        $this->assertSame('', ReaderLanguage::list([], 'de'));
        $this->assertSame('A, B und C', ReaderLanguage::in('de', fn () => ReaderLanguage::listAnd($abc)), 'the language in use');
    }

    public function test_every_language_of_the_app_gives_a_list_with_each_part_once(): void
    {
        foreach (array_keys((array) config('locales.locales')) as $locale) {
            foreach (['list', 'listAnd', 'listOr'] as $kind) {
                $text = ReaderLanguage::$kind(['Q1', 'Q2', 'Q3', 'Q4'], $locale);
                $this->assertMatchesRegularExpression('/^Q1\D+Q2\D+Q3\D+Q4$/u', $text, $locale.' '.$kind);
            }
        }
    }

    public function test_money_keeps_every_digit_and_stands_as_the_language_writes_it(): void
    {
        $this->assertSame('1,234.50 USD', ReaderLanguage::money('1234.50', 'USD'));
        $this->assertSame('$1,234.50', ReaderLanguage::money('1234.5', '$'));
        $this->assertSame('-$3.00', ReaderLanguage::money('-3', '$'));
        $this->assertSame('12 JPY', Money::show(12, 'jpy'));
        $this->assertSame('12.50 USD', Money::show(1250, 'usd'));
        $flat = fn (string $s) => (string) preg_replace('/[\x{00a0}\x{202f}]/u', ' ', $s);
        $this->assertSame('1.234,50 USD', $flat(ReaderLanguage::money('1234.50', 'USD', 2, 'de')));
        $this->assertSame('1 234,50 $', $flat(ReaderLanguage::money('1234.50', '$', 2, 'fr')));
        $this->assertSame('123.456.789.012.345,000001', ReaderLanguage::numberText('123456789012345.000001', 0, 'de'));
        $this->assertSame('not a number', ReaderLanguage::numberText('not a number', 2, 'de'));
    }

    public function test_a_name_keeps_the_order_of_its_language(): void
    {
        $this->assertSame('Dr. Ana María Ruiz', PersonName::full('Ana', 'Ruiz', 'María', 'Dr.'));
        $this->assertSame('山田太郎', PersonName::full('太郎', '山田'), 'the script of the name decides');
        $this->assertSame('Nagy Anna', PersonName::full('Anna', 'Nagy', locale: 'hu'));
        $this->assertSame(['family' => 'Ruiz', 'given' => 'Ana María'], PersonName::parts('Ana María Ruiz'));
        $this->assertSame(['family' => 'Nagy', 'given' => 'Anna'], PersonName::parts('Nagy Anna', 'hu'));
        $this->assertSame('ÉM', PersonName::initials('élan morin petit'));
        $this->assertStringContainsString('use App\Support\PersonName;', (string) file_get_contents((string) (new \ReflectionClass(VCard::class))->getFileName()));
    }

    public function test_a_counted_text_of_a_page_takes_the_form_of_its_number(): void
    {
        $en = '{seats} seat | {seats} seats';
        $this->assertSame('{seats} seat', PagePlural::pick($en, ['seats' => 1]));
        $this->assertSame('{seats} seats', PagePlural::pick($en, ['seats' => '1,234']));
        $this->assertSame('{seats} seats', PagePlural::pick($en, ['seats' => 0]));
        $this->assertSame('one form', PagePlural::pick('one form', ['seats' => 1]));
        $pl = 'miejsce | miejsca | miejsc';
        $this->assertSame(['miejsce', 'miejsca', 'miejsc', 'miejsc', 'miejsca'], array_map(fn ($n) => PagePlural::pick($pl, ['n' => $n], 'pl'), [1, 3, 5, 12, 22]));
        $this->assertSame(['mesto', 'mesti', 'mesta', 'mest', 'mest', 'mesto', 'mesti'], array_map(fn ($n) => PagePlural::pick('mesto | mesti | mesta | mest', ['n' => $n], 'sl'), [1, 2, 3, 5, 21, 101, 102]), 'Slovenian has a form for two');
        $this->assertSame(12.0, PagePlural::numberOf('۱۲'));
        $this->assertNull(PagePlural::countOf(['a' => 1, 'b' => 2]));
        $this->assertSame(9.0, PagePlural::countOf(['done' => 1, 'total' => 9]), 'the word belongs to the whole');
        $this->assertSame(1.0, PagePlural::countOf(['n' => 1, 'total' => 9]));
    }

    public function test_a_count_in_a_record_and_in_a_stored_line_has_its_word(): void
    {
        $this->assertSame('1 judge term', CountedWords::of(1, 'judge term'));
        $this->assertSame('0 judge terms', CountedWords::of(0, 'judge term'));
        $this->assertSame('2 cases need', CountedWords::of(2, 'case needs', 'cases need'));
        $this->assertSame('1 orphaned row at ADM2 (IND)', MarkedText::of('1 orphaned row(s) at ADM2 (IND)'));
        $this->assertSame('16 orphaned rows at ADM2 (IND)', MarkedText::of('16 orphaned row(s) at ADM2 (IND)'));
    }

    /** "row(s)" is no plural in any language. */
    public function test_no_english_text_of_the_catalogues_writes_a_plural_in_brackets(): void
    {
        $bad = [];
        foreach (array_merge([base_path('lang/en.json')], glob(base_path('resources/js/i18n/locales/en/*.json')) ?: []) as $file) {
            $rows = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            array_walk_recursive($rows, function ($text) use (&$bad, $file) {
                if (is_string($text) && preg_match('/\p{L}\((?:s|es|ies)\)/u', $text)) {
                    $bad[] = basename($file).': '.$text;
                }
            });
        }
        $this->assertSame([], $bad);
    }

    /** A value of a translated sentence is a list of the reader, never a join by hand. These places give the text to a program or to a model. */
    public function test_no_translated_sentence_gets_a_list_that_is_joined_by_hand(): void
    {
        $allowed = [
            'app/Services/Flows/Condition.php', // the faults of a flow file, for its author
            'app/Services/Outside/PhoneAttendant.php', // times for the model that answers the phone
        ];
        $bad = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = 'app/'.str_replace('\\', '/', substr($file->getPathname(), strlen(app_path()) + 1));
            if (! str_ends_with($path, '.php') || str_starts_with($path, 'app/Console/') || in_array($path, $allowed, true)) {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $n => $line) {
                if (preg_match('/(?:__|trans_choice)\(.*(?:implode|join)\(\'(?:, | and | or )\'/', $line)) {
                    $bad[] = $path.':'.($n + 1);
                }
            }
        }
        $this->assertSame([], $bad);
    }

    public function test_a_counted_text_with_the_count_zero_does_not_begin_with_a_blank(): void
    {
        $line = '{1} :count test file.|[2,*] :count test files.';
        $said = fn (int $n) => trans_choice($line, $n, ['count' => $n], 'en');
        $this->assertSame(['0 test files.', '1 test file.', '2 test files.'], [$said(0), $said(1), $said(2)]);
        $this->assertSame(' and :n more', trans_choice(' and :n more', 1), 'a text with no signs stays as it is');
    }
}
