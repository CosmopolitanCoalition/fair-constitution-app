<?php

namespace Tests\Feature\Flows\Concerns;

use App\Services\Flows\FlowText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane Q2: THE STANDING CHECK of the words of a refusal. Every flow test that drops its runs calls
 * this first: no reason or citation of an act record a person reads (the act records of every run
 * the test made, and the moves of the sample others) holds a form id ("F-EXE-005") or a word of
 * the jargon list of resources/js/flows/flowTextRules.json. FlowRefusal::forAPerson gives those
 * words; this check reads the stored records, so a path that does not pass through it fails here.
 */
trait RefusalWords
{
    protected function assertRefusalsInPlainWords(): void
    {
        if (! Schema::hasTable('flow_runs')) {
            return;
        }
        foreach (DB::table('flow_runs')->get(['flow_id', 'acts']) as $run) {
            $acts = json_decode((string) $run->acts, true);
            foreach (is_array($acts) ? $acts : [] as $step => $record) {
                $this->assertRecordInPlainWords((string) $run->flow_id.' '.$step, is_array($record) ? $record : []);
            }
        }
    }

    protected function assertRecordInPlainWords(string $where, array $record): void
    {
        $rules = FlowText::rules();
        foreach (['reason', 'citation'] as $field) {
            $text = $record[$field] ?? null;
            if (! is_string($text) || $text === '') {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/'.$rules['form_id'].'/', $text, $where.': a form id in the '.$field.' a person reads: '.$text);
            foreach ((array) $rules['jargon'] as $word) {
                $this->assertDoesNotMatchRegularExpression('/(?<![A-Za-z0-9_-])'.preg_quote((string) $word, '/').'(?![A-Za-z0-9_-])/iu', $text,
                    $where.': the word "'.$word.'" in the '.$field.' a person reads: '.$text);
            }
        }
        foreach ((array) ($record['others'] ?? []) as $i => $move) {
            if (is_array($move)) {
                $this->assertRecordInPlainWords($where.' move '.$i, $move);
            }
        }
    }
}
