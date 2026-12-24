<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\FlowRefusal;
use App\Services\Flows\FlowText;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Lane Q2: the words of a refusal for a person (FlowRefusal::forAPerson), DB-free.
 *
 *   - a form id becomes the form's name, at the start of a sentence with a capital letter;
 *   - every word of the jargon list of flowTextRules.json has a plain word, and it is used;
 *   - a refusal in plain words already passes unchanged and writes no log line;
 *   - the original engine words go to the log;
 *   - an act record maps its reason and citation, and the moves of the sample others.
 */
class FlowRefusalWordsTest extends TestCase
{
    public function test_a_form_id_becomes_the_form_name(): void
    {
        $this->assertSame('The executive order/decision form needs a place.', FlowRefusal::forAPerson('F-EXE-005 needs a place.'));
        $this->assertSame('Filing the petition signature form requires role R-03.', FlowRefusal::forAPerson('Filing F-IND-010 requires role R-03.'));
        $this->assertSame('Filing this form is refused.', FlowRefusal::forAPerson('Filing F-ZZZ-999 is refused.'));
    }

    public function test_every_jargon_word_has_a_plain_word(): void
    {
        foreach ((array) FlowText::rules()['jargon'] as $word) {
            $this->assertArrayHasKey(strtolower((string) $word), FlowRefusal::PLAIN, 'a plain word for "'.$word.'"');
            $plain = FlowRefusal::forAPerson('The '.$word.' is wrong.');
            $this->assertSame([], array_values(array_filter(FlowText::lineFaults($plain), fn ($f) => in_array($f['rule'], ['jargon', 'form'], true))), $plain);
        }
        $this->assertSame('Place is closed for this place.', FlowRefusal::forAPerson('Jurisdiction is closed for this jurisdiction.'));
        $this->assertSame('The jurisdiction_id is required.', FlowRefusal::forAPerson('The jurisdiction_id is required.'), 'a field name is not a word');
    }

    /** The refusal is in the language of the reader, so no English word may be glued into it. */
    public function test_the_words_put_into_a_refusal_are_in_the_language_of_the_reader(): void
    {
        // Set in memory: the entries of lang/es.json would win over a file.
        Lang::setLoaded(['*' => ['*' => ['es' => ['the :form form' => 'el formulario ":form"', 'this form' => 'este formulario', 'place' => 'lugar', 'box' => 'equipo', 'Executive Order/Decision' => 'Orden modelo']]]]);
        try {
            app()->setLocale('es');
            $this->assertSame('El formulario "Orden modelo" necesita un lugar.', FlowRefusal::forAPerson('F-EXE-005 necesita un jurisdiction.'));
            $this->assertSame('Falta este formulario.', FlowRefusal::forAPerson('Falta F-ZZZ-999.'));
            $this->assertSame('El equipo no responde en primera instance.', FlowRefusal::forAPerson('El node no responde en primera instance.'));
        } finally {
            app()->setLocale('en');
            Lang::setLoaded([]);
        }
        $catalogue = json_decode((string) file_get_contents(base_path('lang/en.json')), true);
        foreach ([...array_values(FlowRefusal::PLAIN), 'it', 'this form', 'the :form form'] as $word) {
            $this->assertArrayHasKey($word, $catalogue);
        }
    }

    public function test_plain_words_pass_unchanged_and_the_original_goes_to_the_log(): void
    {
        Log::spy();
        $this->assertSame('An appeal is filed by a party to the original case.', FlowRefusal::forAPerson('An appeal is filed by a party to the original case.'));
        Log::shouldNotHaveReceived('info');

        FlowRefusal::forAPerson('F-IND-027 is filed by a party.');
        Log::shouldHaveReceived('info')->with('flows.refusal.words', ['original' => 'F-IND-027 is filed by a party.'])->once();
    }

    public function test_an_act_record_maps_its_reason_citation_and_the_moves_of_the_others(): void
    {
        $record = FlowRefusal::record(['status' => 'refused', 'form' => 'F-EXE-005', 'reason' => 'Out of the jurisdiction.',
            'citation' => 'Art. III §3; F-EXE-005', 'others' => [['status' => 'refused', 'reason' => 'The node is gone.']]]);
        $this->assertSame('Out of the place.', $record['reason']);
        $this->assertSame('Art. III §3; the executive order/decision form', $record['citation']);
        $this->assertSame('F-EXE-005', $record['form'], 'the form id of the record stays for the screen code');
        $this->assertSame('The box is gone.', $record['others'][0]['reason']);
    }
}
