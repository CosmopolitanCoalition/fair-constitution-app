<?php

namespace Tests\Unit;

use App\Console\Commands\I18nLangFlattenCommand;
use App\Support\ReaderValidator;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Validator;
use Tests\Support\ServerText;
use Tests\TestCase;

/**
 * Wave R: a validation sentence names its field (":attribute"). The name of each field the code
 * validates has words in lang/en/validation.php ("attributes") and the same line in lang/en.json
 * (validation.attributes.<field>), which the translation run reads. The validator shows the line of
 * the reader's language.
 *
 * When this test fails after new code joined: add the line of the new field to
 * lang/en/validation.php and run `php artisan i18n:lang-flatten`.
 *
 * Reads files only. No database. No translation is made.
 */
class ValidationFieldNamesTest extends TestCase
{
    public function test_the_scan_reads_the_fields_of_a_rule_list(): void
    {
        $code = '<?php class A { function f($r) { $r->validate([\'first_name\' => \'required\', \'items.*.name\' => \'string\', \'displayName\' => \'nullable\']);'
            .' Validator::make($r->all(), [\'starts_at\' => \'date\']); return [\'not_a_rule\' => 1]; } function rules() { return [\'email\' => [\'required\']]; } }';
        $this->assertEqualsCanonicalizing(['first_name', 'displayName', 'starts_at', 'email'], ServerText::ruleFields($code));
        $this->assertSame('first name', ServerText::fieldWords('first_name'));
        $this->assertSame('display name', ServerText::fieldWords('displayName'));
    }

    public function test_every_validated_field_has_a_name_in_the_english_catalogue(): void
    {
        $names = (require base_path('lang/en/validation.php'))['attributes'];
        $catalogue = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        $fields = [];
        foreach (ServerText::files(base_path()) as $path => $file) {
            if (str_starts_with($path, 'config/')) {
                continue;
            }
            foreach (ServerText::ruleFields((string) file_get_contents($file)) as $field) {
                $fields[$field] ??= $path;
            }
        }
        $this->assertGreaterThan(500, count($fields), 'The scan reads the rule lists of the server code.');
        $open = [];
        foreach ($fields as $field => $path) {
            $words = $names[$field] ?? null;
            if (! is_string($words) || trim($words) === '' || ($catalogue['validation.attributes.'.$field] ?? null) !== $words) {
                $open[] = $path.'  '.$field;
            }
        }
        $this->assertSame([], $open, "Add the field to 'attributes' in lang/en/validation.php, then run: php artisan i18n:lang-flatten\n".implode("\n", array_slice($open, 0, 60)));
        $this->assertNotContains('validation.attributes', I18nLangFlattenCommand::SKIP, 'The flatten command carries the names of the fields.');
    }

    public function test_a_validation_sentence_names_the_field_in_the_language_of_the_reader(): void
    {
        $this->assertInstanceOf(ReaderValidator::class, Validator::make([], []));
        $said = fn () => Validator::make([], ['starts_at' => 'required'])->errors()->first('starts_at');
        // English is word for word what the framework said before.
        $this->assertSame('The starts at field is required.', $said());

        $dir = sys_get_temp_dir().'/cga_fields_'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/es.json', json_encode(['validation.required' => 'El campo :attribute es obligatorio.', 'validation.attributes.starts_at' => 'inicio']));
        try {
            // The Spanish catalogue of the box holds these keys as well, so only the texts of the test are loaded.
            Lang::setLoaded(['*' => ['*' => ['es' => json_decode((string) file_get_contents($dir.'/es.json'), true)]]]);
            app()->setLocale('es');
            $this->assertSame('El campo inicio es obligatorio.', $said());
            // A name given by the caller still wins, and a field with no line keeps the answer of the framework.
            $this->assertSame('El campo Hora de inicio es obligatorio.', Validator::make([], ['starts_at' => 'required'], [], ['starts_at' => 'Hora de inicio'])->errors()->first('starts_at'));
            $this->assertSame('El campo zz unknown field es obligatorio.', Validator::make([], ['zz_unknown_field' => 'required'])->errors()->first('zz_unknown_field'));
        } finally {
            app()->setLocale('en');
            Lang::setLoaded([]);
            unlink($dir.'/es.json');
            rmdir($dir);
        }
    }
}
